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
     * @return array{0: array<string,string>, 1: array<string,array>, 2: array<string,int>}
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
        $blocks    = [];
        $compiled  = [];
        $blockRows = [];

        preg_match_all('/<tr\b[^>]*>.*?<\/tr>/si', $html, $m);

        $currentBlock = null;
        foreach ($m[0] as $row) {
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
                    // не делаем continue: строка маркера тоже добавляется в блок
                    // (с уже стрипнутой первой ячейкой → для пустых строк-маркеров = пусто)
                // Legacy: чистый ASCII-идентификатор (без пробелов и не число)
                } elseif (preg_match('/^[a-zA-Z_]\w*$/', $cellText)) {
                    $currentBlock = strtolower($cellText);
                    $blocks[$currentBlock] = '';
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

        return [$blocks, $compiled, $blockRows];
    }

    /**
     * Legacy-парсер: блоки отмечены <comment>blockName</comment>.
     */
    private static function parseCommentBlocks(string $html): array
    {
        $blocks    = [];
        $compiled  = [];
        $blockRows = [];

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

        return [$blocks, $compiled, $blockRows];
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
        //   {$fieldname:flags}     — поле с флагами (флаги могут содержать SUM(N))
        $pattern = '/(\{\$(?:SUM\(\$\w+,\d+\)|\w+)(?::[\w,\(\)$,]+)?\})/i';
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
                // Обычный плейсхолдер: {$name} или {$name:flags}
                } elseif (preg_match('/^\{\$(\w+)(?::([\w,\(\)$,]+))?\}$/i', $part, $mm)) {
                    $result[] = self::parseFlags($mm[1], $mm[2] ?? '');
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
     */
    public static function parseFlags(string $name, string $flags): array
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
        ];

        if ($flags === '') {
            return $chunk;
        }

        // Разбиваем по запятой; поддерживаем SUM(N) как единый токен
        if (str_contains($flags, ',')) {
            $flagList = explode(',', $flags);
        } else {
            preg_match_all('/SUM\(\d+\)|datetime|date|upper|lower|f\d+|max\d+|[zs]/', $flags, $fm);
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
