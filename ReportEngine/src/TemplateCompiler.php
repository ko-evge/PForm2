<?php

declare(strict_types=1);

/**
 * TemplateCompiler — парсер и компилятор шаблонов для PForm2 ReportEngine.
 *
 * Формат шаблона (маркер-колонка, Option B):
 *   Колонка A в LibreOffice Calc — маркер блока.
 *   {blockname} — начало блока (на своей строке).
 *   {/}         — конец блока (на своей строке).
 *   Строки между {block} и {/} — содержимое блока.
 *   Строки ВНЕ блоков (между {/} и следующим {block}) — игнорируются.
 *
 *   | {title}  |                              |                 |
 *   |          | {$report_title}              | {$date:date}    |
 *   | {/}      |                              |                 |
 *   |          |  (пустая строка — игнорируется, вне блока)    |
 *   | {item}   |                              |                 |
 *   |          | {$name}                      | {$qty:SUM(1),f2,z} |
 *   |          | {$description}               |                 |
 *   | {/}      |                              |                 |
 *
 * Синтаксис плейсхолдеров:
 *   {$field}                — вывести поле
 *   {$field:flags}          — вывести с флагами
 *   {$field,N}               — вывести поле, зарезервировав ширину под N символов
 *                              (сейчас использует только __rownum__ — см.
 *                              ReportEngine::doRender(): min-width:{N}ch +
 *                              nowrap, чтобы номер строки не разрывался
 *                              посимвольно в узкой колонке)
 *   {$field,N:flags}         — то же вместе с флагами
 *   {$SUM($field,N)}        — вывести аккумулятор N поля field и обнулить его
 *   {$SUM($field,N):flags}  — то же с форматированием
 *
 * Флаги (через запятую):
 *   z          — подавить ноль (вывести '' вместо 0)
 *   s          — подавить повтор (вывести '—' если значение совпадает с предыдущим)
 *   SUM(N)     — аккумулировать значение в N аккумуляторов поля (N = 1, 2, 3...)
 *                Синтаксис: {$qty:SUM(2)} создаёт qty[1] и qty[2]
 *   fN         — форматировать как число с N знаками после запятой (f2, f4)
 *   date       — форматировать дату (Y-m-d → d.m.Y)
 *   datetime   — форматировать дату+время
 *   upper      — привести к верхнему регистру
 *   lower      — привести к нижнему регистру
 *   maxN       — обрезать до N символов
 *
 * Поддерживается и legacy формат comment-блоков.
 */
class TemplateCompiler
{
    /**
     * Парсит HTML, выделяет блоки. Автоматически выбирает формат шаблона.
     *
     * @return array{0: array<string,string>, 1: array<string,array>, 2: array<string,int>, 3: array<string,string>}
     */
    public static function parseHtmlBlocks(string $html): array
    {
        if (stripos($html, '<comment>') !== false) {
            return self::parseCommentBlocks($html);
        }
        return self::parseMarkerColumnBlocks($html);
    }

    /**
     * Парсер маркер-колонки (Option B).
     *
     * Имя блока в первой ячейке строки:
     *   - {blockname}  — начало блока (строка-маркер, без контента)
     *   - {/}          — конец блока; строки между {/} и следующим {block} игнорируются
     *   - blockname    — legacy (ASCII-идентификатор без пробелов, для совместимости)
     *
     * Первая ячейка стрипается из вывода (это маркерная колонка, не данные).
     * Кириллица, цифры, пробелы — не маркер, строка принадлежит текущему блоку.
     */
    private static function parseMarkerColumnBlocks(string $html): array
    {
        $blocks      = [];
        $compiled    = [];
        $blockRows   = [];
        $blockStyles = [];

        // Разбиваем по <table> — каждая таблица может содержать блоки со своим стилем
        $tables = preg_split('/<table\b([^>]*)>/si', $html, -1, PREG_SPLIT_DELIM_CAPTURE);
        $currentTableStyle = '';
        $allRows = [];
        for ($ti = 0; $ti < count($tables); $ti++) {
            if ($ti % 2 === 1) {
                // Нечётные = атрибуты <table ...>
                if (preg_match('/style="([^"]*)"/i', $tables[$ti], $sm)) {
                    $currentTableStyle = $sm[1];
                } else {
                    $currentTableStyle = '';
                }
                continue;
            }
            preg_match_all('/<tr\b[^>]*>.*?<\/tr>/si', $tables[$ti], $m);
            foreach ($m[0] as $row) {
                $allRows[] = ['row' => $row, 'tableStyle' => $currentTableStyle];
            }
        }

        $currentBlock = null;
        foreach ($allRows as $item) {
            $row = $item['row'];
            if (preg_match('/<t[dh]\b[^>]*>(.*?)<\/t[dh]>/si', $row, $cm)) {
                $cellText = trim(strip_tags(html_entity_decode($cm[1], ENT_QUOTES | ENT_HTML5, 'UTF-8')));

                // Закрывающий маркер {/} — конец текущего блока
                if ($cellText === '{/}') {
                    $currentBlock = null;
                    continue;  // строку {/} не добавляем в вывод
                }

                // Формат {blockname} — начало нового блока
                if (preg_match('/^\{([a-zA-Z_]\w*)\}$/', $cellText, $bm)) {
                    $currentBlock = strtolower($bm[1]);
                    $blocks[$currentBlock] = '';
                    $blockStyles[$currentBlock] = $item['tableStyle'];
                    // Пропускать строку только если остальные ячейки пусты
                    // (реальные шаблоны LibreOffice: маркер и данные на разных строках)
                    // Если в строке есть данные после первой ячейки — включаем (совместимость)
                    $restText = trim(strip_tags(preg_replace('/<t[dh]\b[^>]*>.*?<\/t[dh]>/si', '', $row, 1)));
                    if ($restText === '') {
                        continue;
                    }
                // Legacy: чистый ASCII-идентификатор (без пробелов и не число)
                } elseif (preg_match('/^[a-zA-Z_]\w*$/', $cellText)) {
                    $currentBlock = strtolower($cellText);
                    $blocks[$currentBlock] = '';
                    $blockStyles[$currentBlock] = $item['tableStyle'];
                    $restText = trim(strip_tags(preg_replace('/<t[dh]\b[^>]*>.*?<\/t[dh]>/si', '', $row, 1)));
                    if ($restText === '') {
                        continue;
                    }
                }
            }

            // Строки вне блоков (между {/} и следующим {block}) игнорируются
            if ($currentBlock !== null) {
                // Стрипаем первую ячейку — это маркерная колонка
                $clean = preg_replace('/<t[dh]\b[^>]*>.*?<\/t[dh]>/si', '', $row, 1);
                $blocks[$currentBlock] .= $clean . "\n";
            }
        }

        foreach ($blocks as $name => $tpl) {
            $compiled[$name]  = self::compileTemplate($tpl);
            preg_match_all('/<tr\b/i', $tpl, $trm);
            $blockRows[$name] = max(1, count($trm[0]));
        }

        return [$blocks, $compiled, $blockRows, $blockStyles ?? []];
    }

    /**
     * Legacy-парсер: блоки отмечены <comment>blockName</comment>.
     */
    private static function parseCommentBlocks(string $html): array
    {
        $blocks      = [];
        $compiled    = [];
        $blockRows   = [];
        $blockStyles = []; // legacy формат не поддерживает per-block стили

        preg_match_all('/<tr\b[^>]*>.*?<\/tr>/si', $html, $m);

        $currentBlock = null;
        foreach ($m[0] as $row) {
            if (preg_match('/<comment>(.*?)<\/comment>/si', $row, $cm)) {
                $currentBlock = strtolower(trim($cm[1]));
                $blocks[$currentBlock] = '';
            }

            if ($currentBlock !== null) {
                $clean = preg_replace('/<a\s+class="comment-indicator"><\/a>\s*/si', '', $row);
                $clean = preg_replace('/<comment>.*?<\/comment>/si', '', $clean);
                $blocks[$currentBlock] .= $clean . "\n";
            }
        }

        foreach ($blocks as $name => $tpl) {
            $compiled[$name]  = self::compileTemplate($tpl);
            preg_match_all('/<tr\b/i', $tpl, $trm);
            $blockRows[$name] = max(1, count($trm[0]));
        }

        return [$blocks, $compiled, $blockRows, $blockStyles ?? []];
    }

    /**
     * Компилирует HTML-шаблон в массив чанков (литерал | плейсхолдер).
     *
     * Чанк-строка = литерал HTML.
     * Чанк-массив = плейсхолдер (поле, аккумулятор или SUM-вывод).
     */
    public static function compileTemplate(string $tpl): array
    {
        // Сплит по плейсхолдерам:
        //   {$SUM($field,N)}      — вывод аккумулятора N поля field (и его обнуление)
        //   {$SUM($field,N):flags} — то же с форматированием
        //   {$fieldname}           — простое поле
        //   {$fieldname,N}         — поле с резервом ширины под N символов
        //   {$fieldname:flags}     — поле с флагами (флаги могут содержать SUM(N))
        //   {$fieldname,N:flags}   — резерв ширины вместе с флагами
        $pattern = '/(\{\$(?:SUM\(\$\w+,\d+\)|\w+(?:,\d+)?)(?::[\w,\(\)$,]+)?\})/i';
        $parts   = preg_split($pattern, $tpl, -1, PREG_SPLIT_DELIM_CAPTURE);
        $result  = [];

        foreach ($parts as $part) {
            if ($part === '') {
                continue;
            }

            if (substr($part, 0, 2) === '{$') {
                // SUM-вывод: {$SUM($field,N)} или {$SUM($field,N):flags}
                if (preg_match('/^\{\$SUM\(\$(\w+),(\d+)\)(?::([\w,\(\)$,]+))?\}$/i', $part, $mm)) {
                    $chunk = self::parseFlags('', $mm[3] ?? '');
                    $chunk['sum_of_field'] = $mm[1];  // имя поля
                    $chunk['sum_of_level'] = (int)$mm[2];  // номер аккумулятора поля
                    $result[] = $chunk;
                // Обычный плейсхолдер: {$name}, {$name,N}, {$name:flags}, {$name,N:flags}
                } elseif (preg_match('/^\{\$(\w+)(?:,(\d+))?(?::([\w,\(\)$,]+))?\}$/i', $part, $mm)) {
                    $result[] = self::parseFlags($mm[1], $mm[3] ?? '', (int)($mm[2] ?? 0));
                } else {
                    $result[] = $part;  // нераспознанный — как литерал
                }
            } else {
                $result[] = $part;
            }
        }

        return $result;
    }

    /**
     * Парсит строку флагов плейсхолдера.
     *
     * Структура чанка-плейсхолдера:
     *   'name'         string    — имя поля (для {$field:flags})
     *   'z'            bool      — подавлять нули
     *   's'            bool      — подавлять повторы
     *   'acc'          int[]     — номера аккумуляторов для накопления (SUM(N) → [1..N])
     *   'sum_of_field' string|null — если не null: вывести аккумулятор (поле)
     *   'sum_of_level' int|null  — если не null: уровень аккумулятора (N в {$SUM($field,N)})
     *   'fmt'          string    — '' | 'f' | 'date' | 'datetime' | 'upper' | 'lower'
     *   'precision'    int       — знаков после запятой (для fmt='f')
     *   'maxlen'       int       — максимальная длина строки (0 = без ограничений)
     *   'digits'       int       — резерв ширины в символах, из {$field,N} (0 = не задан;
     *                              сейчас использует только __rownum__, см. ReportEngine::doRender())
     */
    public static function parseFlags(string $name, string $flags, int $digits = 0): array
    {
        $chunk = [
            'name'         => $name,
            'z'            => false,
            's'            => false,
            'acc'          => [],      // int[] — номера аккумуляторов для накопления
            'sum_of_field' => null,    // string|null — имя поля для вывода аккумулятора
            'sum_of_level' => null,    // int|null — номер уровня аккумулятора
            'fmt'          => '',
            'precision'    => 0,
            'maxlen'       => 0,
            'digits'       => $digits,
            'nowrap'       => false,
        ];

        if ($flags === '') {
            return $chunk;
        }

        // Разбиваем по запятой; поддерживаем SUM(N) как единый токен
        if (str_contains($flags, ',')) {
            $flagList = explode(',', $flags);
        } else {
            preg_match_all('/SUM\(\d+\)|datetime|date|upper|lower|nowrap|f\d+|max\d+|[zs]/', $flags, $fm);
            $flagList = $fm[0];
        }

        foreach ($flagList as $flag) {
            $flag = trim($flag);
            if ($flag === '') {
                continue;
            }

            if ($flag === 'z') {
                $chunk['z'] = true;
            } elseif ($flag === 's') {
                $chunk['s'] = true;
            } elseif ($flag === 'nowrap') {
                $chunk['nowrap'] = true;
            } elseif (preg_match('/^SUM\((\d+)\)$/i', $flag, $sm)) {
                // SUM(N) = создать N аккумуляторов для этого поля: [1, 2, ..., N]
                // Пример: {$qty:SUM(2),f2} → копит qty в qty[1] и qty[2]
                // Вывод: {$SUM($qty,1)} → выводит qty[1] и обнуляет его
                $levels = (int)$sm[1];
                for ($i = 1; $i <= $levels; $i++) {
                    if (!in_array($i, $chunk['acc'], true)) {
                        $chunk['acc'][] = $i;
                    }
                }
            } elseif (preg_match('/^f(\d+)$/i', $flag, $sm)) {
                $chunk['fmt']       = 'f';
                $chunk['precision'] = (int)$sm[1];
            } elseif (in_array($flag, ['date', 'datetime', 'upper', 'lower'], true)) {
                $chunk['fmt'] = $flag;
            } elseif (preg_match('/^max(\d+)$/i', $flag, $sm)) {
                $chunk['maxlen'] = (int)$sm[1];
            }
        }

        return $chunk;
    }

    /**
     * Проверяет, является ли значение нулём (учитывает форматы: 0, 0.00, 0,00, пусто).
     */
    public static function isZero(string $val): bool
    {
        $v = preg_replace('/[\s\xc2\xa0]/u', '', $val);
        $v = str_replace(',', '.', $v);
        return $v === '' || $v === '0' || (is_numeric($v) && (float)$v === 0.0);
    }

    /**
     * Нормализует числовую строку для арифметики (пробелы и запятые → float).
     */
    public static function normalizeNumericValue(string $val): float
    {
        $v = preg_replace('/[\s\xc2\xa0]/u', '', $val);
        $v = str_replace(',', '.', $v);
        return (float)$v;
    }
}
