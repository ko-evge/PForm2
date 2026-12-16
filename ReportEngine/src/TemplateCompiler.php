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
        $blocks        = [];
        $compiled      = [];
        $blockRows     = [];
        $blockStyles   = [];
        $fieldGeometry = [];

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

        $cellGroups = [];
        foreach ($blocks as $name => $tpl) {
            $compiled[$name]  = self::compileTemplate($tpl);
            $blockRows[$name] = self::blockHeightPx($tpl);
            $fieldGeometry[$name] = self::extractFieldGeometry($tpl);
            $cellGroups[$name]   = self::extractCellGroups($tpl);
        }

        return [$blocks, $compiled, $blockRows, $blockStyles ?? [], $fieldGeometry ?? [], $cellGroups];
    }

    /**
     * Ширина колонки (px) и размер шрифта (px) КАЖДОГО текстового поля —
     * нужно для оценки автоматического переноса строки при реальных данных
     * (см. ReportEngine::estimateWrappedLines()): ширина колонки фиксирована
     * автором шаблона и не меняется, а фактическое значение поля (например,
     * длинное название товара/компании) может её превысить — тогда браузер
     * перенесёт его на 2 и более строк, и высота СТРОКИ должна вырасти
     * соответственно, иначе разрыв страницы снова разъедется с реальной
     * печатью (см. память report_pagination_px).
     *
     * Числовые поля (fmt='f'/'date'/'datetime') и поля с флагом nowrap не
     * подвержены переносу на практике (короткие, фиксированного формата) —
     * их геометрию тоже извлекаем (дёшево), но ReportEngine решает не
     * применять к ним оценку переноса (см. isWrappable() там).
     */
    private static function extractFieldGeometry(string $tpl): array
    {
        $geometry = [];
        preg_match_all('/<t[dh]\b([^>]*)>(.*?)<\/t[dh]>/si', $tpl, $cells, PREG_SET_ORDER);
        foreach ($cells as $cell) {
            $style = $cell[1];
            $inner = $cell[2];
            if (!preg_match_all('/\{\$(\w+)(?:,\d+)?(?::[\w,\(\)$,]+)?\}/i', $inner, $fm)) {
                continue;
            }
            $width = 0;
            if (preg_match('/width\s*:\s*(\d+)\s*px/i', $style, $wm)) {
                $width = (int)$wm[1];
            }
            $fontSize = 12; // разумный дефолт, если автор не указал явно
            if (preg_match('/font-size\s*:\s*(\d+)\s*px/i', $style, $fsm)) {
                $fontSize = (int)$fsm[1];
            }
            foreach ($fm[1] as $fieldName) {
                $geometry[$fieldName] = ['width' => $width, 'fontSize' => $fontSize];
            }
        }
        return $geometry;
    }

    /**
     * Ячейки с ДВУМЯ И БОЛЕЕ полями на одной физической строке (например
     * "Doc #{$kd_dk} — {$dt_dk}" плюс "{$ps_name} &rarr; {$sk_name}" в одной
     * <td> у doc_header) — extractFieldGeometry() выше оценивает перенос
     * КАЖДОГО поля по отдельности против ширины всей ячейки, и пропускает
     * случаи, когда каждое поле само по себе короткое, но вместе со
     * статическим текстом ("Doc #", "—", "&rarr;") они не помещаются
     * (найдено 2026-07-22 на doc_header — реальная высота была вдвое больше
     * расчётной, движок молчал). Возвращает для каждой такой ячейки шаблон
     * с плейсхолдерами как есть — ReportEngine::estimateExtraHeight()
     * подставит реальные значения и оценит перенос СТРОКИ ЦЕЛИКОМ.
     */
    private static function extractCellGroups(string $tpl): array
    {
        $groups = [];
        preg_match_all('/<t[dh]\b([^>]*)>(.*?)<\/t[dh]>/si', $tpl, $cells, PREG_SET_ORDER);
        foreach ($cells as $cell) {
            $style = $cell[1];
            $inner = $cell[2];
            if (!preg_match_all('/\{\$(\w+)(?:,\d+)?(?::[\w,\(\)$,]+)?\}/i', $inner, $fm)) {
                continue;
            }
            if (count($fm[1]) < 2) {
                continue; // одно поле — уже точно покрыто extractFieldGeometry()
            }
            $width = 0;
            if (preg_match('/width\s*:\s*(\d+)\s*px/i', $style, $wm)) {
                $width = (int)$wm[1];
            }
            $fontSize = 12;
            if (preg_match('/font-size\s*:\s*(\d+)\s*px/i', $style, $fsm)) {
                $fontSize = (int)$fsm[1];
            }
            $literalTemplate = trim(preg_replace('/\s+/', ' ', strip_tags($inner)));
            $groups[] = [
                'template'     => $literalTemplate,
                'placeholders' => $fm[0],
                'fields'       => $fm[1],
                'width'        => $width,
                'fontSize'     => $fontSize,
            ];
        }
        return $groups;
    }

    /**
     * Реальная высота блока в px — сумма высот его <tr> (не количество строк).
     * Раньше здесь считалось количество <tr> ("строк"), унаследовано из
     * текстового PFORM, где строка печати всегда одной и той же высоты.
     * В HTML-отчётах высота строки различается между блоками (шапка колонок,
     * шапка документа, данные) — печатная пагинация (ReportEngine::newPage()/
     * pageEnd) должна знать РЕАЛЬНУЮ высоту, иначе принудительный разрыв
     * страницы ставится не там, где контент реально кончается.
     * DEF_ROW_H=24 — высота строки по умолчанию в editor2 (DEF_H), если
     * автор шаблона явно не указал height у конкретной строки.
     */
    private static function blockHeightPx(string $tpl): int
    {
        $defRowH = 24;
        preg_match_all('/<tr\b([^>]*)>/i', $tpl, $trm);
        if (!$trm[1]) return $defRowH;
        $sum = 0;
        foreach ($trm[1] as $attrs) {
            if (preg_match('/height\s*:\s*(\d+)\s*px/i', $attrs, $hm)) {
                $sum += (int)$hm[1];
            } else {
                $sum += $defRowH;
            }
        }
        return max(1, $sum);
    }

    /**
     * Legacy-парсер: блоки отмечены <comment>blockName</comment>.
     */
    private static function parseCommentBlocks(string $html): array
    {
        $blocks        = [];
        $compiled      = [];
        $blockRows     = [];
        $blockStyles   = []; // legacy формат не поддерживает per-block стили
        $fieldGeometry = [];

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

        $cellGroups = [];
        foreach ($blocks as $name => $tpl) {
            $compiled[$name]  = self::compileTemplate($tpl);
            $blockRows[$name] = self::blockHeightPx($tpl);
            $fieldGeometry[$name] = self::extractFieldGeometry($tpl);
            $cellGroups[$name]   = self::extractCellGroups($tpl);
        }

        return [$blocks, $compiled, $blockRows, $blockStyles ?? [], $fieldGeometry ?? [], $cellGroups];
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
     *   'fmt'          string    — '' | 'f' | 'date' | 'datetime' | 'upper' | 'lower' | 'num' (число как есть, без форматирования — для Excel)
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
            'raw'          => false,   // true — значение вставляется как HTML без экранирования
        ];

        if ($flags === '') {
            return $chunk;
        }

        // Разбиваем по запятой; поддерживаем SUM(N) как единый токен
        if (str_contains($flags, ',')) {
            $flagList = explode(',', $flags);
        } else {
            preg_match_all('/SUM\(\d+\)|datetime|date|upper|lower|nowrap|raw|num|f\d+|max\d+|[zs]/', $flags, $fm);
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
            } elseif ($flag === 'raw') {
                $chunk['raw'] = true;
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
            } elseif (in_array($flag, ['date', 'datetime', 'upper', 'lower', 'num'], true)) {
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
