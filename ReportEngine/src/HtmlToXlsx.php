<?php
/**
 * HtmlToXlsx — превращает готовый HTML отчёта PForm2 в файл XLSX.
 *
 * Идея «общей сетки колонок»: у каждого блока отчёта своя таблица со своим
 * числом колонок и своей шириной (шапка 3 колонки, данные 8, итоги 5), и
 * поэтому в одном листе Excel они не совпадают. Берём границы колонок ВСЕХ
 * блоков и строим одну мелкую общую сетку; каждое поле блока — это
 * объединённая ячейка на нужное число мелких колонок. Самые густые строки
 * (обычно данные) задают сетку первыми и остаются без объединений —
 * фильтр и сортировка в Excel работают там, где они нужны.
 *
 * Числа и даты приходят из движка как <span data-t="n|d" data-v="…">
 * (ReportEngine::$typedCells) — конвертер не угадывает тип по виду текста.
 *
 * Без зависимостей: только DOM и ZipArchive.
 */
declare(strict_types=1);

final class HtmlToXlsx
{
    /** Блоки, нужные только для печати (страничные колонтитулы и т.п.). */
    public const PRINT_ONLY = ['page-footer', 'page-header', 'pagebreak', 'pgfooter', 'pgheader'];

    /** Допуск слияния близких границ колонок, px. */
    private float $tol = 15.0;

    /** Опорная сетка (границы самых густых строк) — для diagnose(). */
    private array $dense = [];

    /** @var list<array<string,mixed>> реестры стилей: ключ => индекс */
    private array $fonts = [], $fills = [], $xfs = [], $numFmts = [];

    public function __construct(float $tolerancePx = 15.0)
    {
        $this->tol = $tolerancePx;
    }

    /** @return string байты XLSX */
    public static function convert(string $html, float $tolerancePx = 15.0): string
    {
        return (new self($tolerancePx))->build($html);
    }

    // ------------------------------------------------------------------ разбор

    /** @return list<array{name:string,rows:list<array>}> */
    private function parseBlocks(string $html): array
    {
        $dom = new DOMDocument();
        $prev = libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NOWARNING | LIBXML_NOERROR);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);

        $blocks = [];
        $seenHeads = [];
        // Блок — это либо отдельная <table class="pf2-blk blk-имя"> (режим setBlockTables(true), так работает IMS),
        // либо <tbody class="blk-имя"> внутри одной общей таблицы (режим движка по умолчанию).
        $xp = new DOMXPath($dom);
        foreach ($xp->query("//table[contains(@class,'pf2-blk')] | //tbody[contains(@class,'blk-')]") as $table) {
            $cls = $table->getAttribute('class');
            if (!preg_match('/blk-([\w-]+)/', $cls, $m)) {
                continue;
            }
            $name = $m[1];
            if (in_array($name, self::PRINT_ONLY, true)) {
                continue;
            }
            $rows = [];
            foreach ($table->getElementsByTagName('tr') as $tr) {
                $row = ['style' => $tr->getAttribute('style'), 'cells' => []];
                foreach ($tr->childNodes as $td) {
                    if (!($td instanceof DOMElement) || !in_array($td->tagName, ['td', 'th'], true)) {
                        continue;
                    }
                    $row['cells'][] = $this->parseCell($td);
                }
                if ($row['cells']) {
                    $rows[] = $row;
                }
            }
            // Шапка таблицы повторяется на каждой странице печати — в Excel нужна одна.
            if (str_starts_with($name, 'colhead')) {
                $key = $name . '|' . implode('|', array_map(fn($r) => implode('/', array_column($r['cells'], 'text')), $rows));
                if (isset($seenHeads[$key])) {
                    continue;
                }
                $seenHeads[$key] = true;
            }
            $blocks[] = ['name' => $name, 'rows' => $this->withEdges($rows)];
        }
        return $blocks;
    }

    private function parseCell(DOMElement $td): array
    {
        $style = $td->getAttribute('style');
        $w = $this->css($style, 'width');
        $cell = [
            'style' => $style,
            'span'  => max(1, (int)($td->getAttribute('colspan') ?: 1)),
            'w'     => ($w !== null && str_ends_with($w, 'px')) ? (float)$w : null,
            'text'  => '', 'type' => 's', 'val' => null,
        ];
        // Типизированное значение: единственный <span data-t data-v> в ячейке.
        foreach ($td->getElementsByTagName('span') as $sp) {
            if ($sp->hasAttribute('data-v') && trim($td->textContent) === trim($sp->textContent)) {
                $cell['type'] = $sp->getAttribute('data-t') === 'd' ? 'd' : 'n';
                $cell['val']  = $sp->getAttribute('data-v');
                $cell['fmt']  = trim($sp->textContent);
                break;
            }
        }
        $cell['text'] = trim(str_replace("\xC2\xA0", ' ', $this->textOf($td)));
        return $cell;
    }

    private function textOf(DOMNode $n): string
    {
        $out = '';
        foreach ($n->childNodes as $c) {
            if ($c instanceof DOMElement) {
                if ($c->tagName === 'br') { $out .= "\n"; continue; }
                if ($c->tagName === 'img') { continue; }
            }
            $out .= $c instanceof DOMText ? $c->nodeValue : $this->textOf($c);
        }
        return $out;
    }

    private function css(string $style, string $key): ?string
    {
        return preg_match('/(?:^|;)\s*' . preg_quote($key, '/') . ':\s*([^;]+)/i', $style, $m) ? trim($m[1]) : null;
    }

    /** Накопленные границы колонок строки (px); строки без ширин не участвуют. */
    private function withEdges(array $rows): array
    {
        foreach ($rows as &$r) {
            $x = 0.0; $edges = []; $ok = true;
            foreach ($r['cells'] as &$c) {
                if ($c['w'] === null) { $ok = false; break; }
                $x += $c['w']; $edges[] = $x; $c['x1'] = $x;
            }
            unset($c);
            $r['edges'] = $ok ? $edges : null;
            $r['total'] = $ok ? $x : null;
        }
        unset($r);
        return $rows;
    }

    /**
     * Находит блоки, чьи границы колонок не ложатся на сетку самых густых строк отчёта.
     * Такой блок в печати выглядит «чуть сдвинутым», а в Excel порождает лишние узкие колонки.
     * Работает по готовому HTML, поэтому видит именно те блоки, что реально напечатал отчёт
     * в данном режиме (короткий/полный, с группировкой или без).
     *
     * Блоки-шапки (`header`, заголовок отчёта) не проверяются — их раскладка свободная.
     *
     * @return array<string,array{cells:int,width:int,off:list<int>}> имя блока => что не совпало
     */
    public static function diagnose(string $html, float $tolerancePx = 15.0): array
    {
        $o = new self($tolerancePx);
        $blocks = $o->parseBlocks($html);
        $o->buildGrid($blocks);
        $out = [];
        foreach ($blocks as $b) {
            if ($b['name'] === 'header' || isset($out[$b['name']])) {
                continue;
            }
            foreach ($b['rows'] as $r) {
                if (!$r['edges']) { continue; }
                $off = [];
                foreach ($r['edges'] as $e) {
                    $x = $e * $r['k'];
                    $near = false;
                    foreach ($o->dense as $d) { if (abs($x - $d) < $tolerancePx) { $near = true; break; } }
                    if (!$near) { $off[] = (int)round($e); }
                }
                if ($off) {
                    $out[$b['name']] = ['cells' => count($r['edges']), 'width' => (int)round($r['total']), 'off' => $off];
                    break;
                }
            }
        }
        return $out;
    }

    // ------------------------------------------------------------------ сетка

    /** @return array{0:list<float>,1:float} сетка (правые границы) и целевая ширина */
    private function buildGrid(array &$blocks): array
    {
        $dens = [];
        $maxC = 0;
        foreach ($blocks as $b) {
            foreach ($b['rows'] as $r) {
                if ($r['edges']) {
                    $k = count($r['edges']) . '/' . (int)round($r['total']);
                    $dens[$k] = ($dens[$k] ?? 0) + 1;
                    $maxC = max($maxC, count($r['edges']));
                }
            }
        }
        if (!$dens) {
            return [[], 0.0];
        }
        // Целевая ширина — у самой густой строки (по ней фильтр/сортировка).
        $best = null;
        foreach ($dens as $k => $n) {
            [$c, $t] = array_map('intval', explode('/', $k));
            if ($best === null || [$c, $n] > [$best[0], $best[2]]) {
                $best = [$c, $t, $n];
            }
        }
        $T = (float)$best[1];

        // Опорная сетка — границы самых густых строк как есть.
        $dense = [];
        foreach ($blocks as $b) {
            foreach ($b['rows'] as $r) {
                if ($r['edges'] && count($r['edges']) === $maxC) {
                    foreach ($r['edges'] as $e) { $dense[] = round($e); }
                }
            }
        }
        $this->dense = array_values(array_unique($dense));
        $hits = function (array $r, float $k) use ($dense): int {
            $n = 0;
            foreach ($r['edges'] as $e) {
                foreach ($dense as $d) { if (abs($e * $k - $d) < $this->tol) { $n++; break; } }
            }
            return $n;
        };
        // Строка либо уже лежит на опорной сетке (k=1), либо — как шапка другой
        // ширины — приводится к целевой ширине.
        $all = [];
        foreach ($blocks as &$b) {
            foreach ($b['rows'] as &$r) {
                if (!$r['edges']) { continue; }
                $k2 = $T / $r['total'];
                $r['k'] = $hits($r, 1.0) >= $hits($r, $k2) ? 1.0 : $k2;
                $all[] = $r;
            }
            unset($r);
        }
        unset($b);

        // Самые густые строки задают сетку первыми, остальные границы прижимаются.
        usort($all, fn($a, $b) => count($b['edges']) <=> count($a['edges']));
        $grid = [];
        foreach ($all as $r) {
            foreach ($r['edges'] as $e) {
                $x = round($e * $r['k'], 1);
                $near = false;
                foreach ($grid as $g) { if (abs($x - $g) < $this->tol) { $near = true; break; } }
                if (!$near) { $grid[] = $x; }
            }
        }
        sort($grid);
        $grid = array_values(array_filter($grid, fn($g) => $g < $T - $this->tol));
        $grid[] = $T;
        return [$grid, $T];
    }

    private function snap(array $grid, float $x): int
    {
        $bi = 0; $bd = INF;
        foreach ($grid as $i => $g) {
            if (abs($g - $x) < $bd) { $bd = abs($g - $x); $bi = $i; }
        }
        return $bi;
    }

    // ------------------------------------------------------------------ сборка

    private function build(string $html): string
    {
        $blocks = $this->parseBlocks($html);
        [$grid, $T] = $this->buildGrid($blocks);
        $this->fonts = $this->fills = $this->xfs = $this->numFmts = [];
        $this->xf([]);                                   // xf 0 — умолчание

        $rowsXml = [];
        $merges  = [];
        $xr = 0;
        foreach ($blocks as $b) {
            foreach ($b['rows'] as $r) {
                if (!$r['edges']) { continue; }
                $xr++;
                $left = 0; $cellsXml = '';
                foreach ($r['cells'] as $c) {
                    $a = $left;
                    $bi = max($a, $this->snap($grid, $c['x1'] * $r['k']));
                    $left = $bi + 1;
                    $cellsXml .= $this->cellXml($xr, $a, $c);
                    for ($i = $a + 1; $i <= $bi; $i++) {        // пустые клетки внутри объединения — со стилем (заливка)
                        $cellsXml .= '<c r="' . $this->ref($xr, $i) . '" s="' . $this->xf($this->styleOf($c)) . '"/>';
                    }
                    if ($bi > $a) {
                        $merges[] = $this->ref($xr, $a) . ':' . $this->ref($xr, $bi);
                    }
                }
                // Шапка таблицы (серая заливка, несколько ячеек) — высота по переносу текста.
                $h = $this->css($r['style'], 'height');
                $isHead = count($r['cells']) > 1 && str_contains($r['cells'][0]['style'], 'background-color');
                $ht = ($h !== null && !$isHead) ? ' ht="' . round((float)$h * 0.75, 2) . '" customHeight="1"' : '';
                $rowsXml[] = '<row r="' . $xr . '"' . $ht . '>' . $cellsXml . '</row>';
            }
        }

        $cols = '';
        $prev = 0.0;
        foreach ($grid as $i => $g) {
            $cols .= '<col min="' . ($i + 1) . '" max="' . ($i + 1) . '" width="' . round(($g - $prev) / 7, 2) . '" customWidth="1"/>';
            $prev = $g;
        }
        $sheet = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<sheetPr><pageSetUpPr fitToPage="1"/></sheetPr>'
            . ($cols ? '<cols>' . $cols . '</cols>' : '')
            . '<sheetData>' . implode('', $rowsXml) . '</sheetData>'
            . ($merges ? '<mergeCells count="' . count($merges) . '">'
                . implode('', array_map(fn($m) => '<mergeCell ref="' . $m . '"/>', $merges)) . '</mergeCells>' : '')
            . '<pageMargins left="0.5" right="0.5" top="0.5" bottom="0.5" header="0.3" footer="0.3"/>'
            . '<pageSetup orientation="landscape" fitToWidth="1" fitToHeight="0"/>'
            . '</worksheet>';

        return $this->zip($sheet);
    }

    private function cellXml(int $row, int $col, array $c): string
    {
        $r = $this->ref($row, $col);
        $style = $this->styleOf($c);
        if ($c['type'] === 'n' && is_numeric($c['val'])) {
            $nf = $this->numFmtFor($c['fmt'] ?? '');
            $style['numFmt'] = $nf === 'General' ? null : $nf;
            return '<c r="' . $r . '" s="' . $this->xf($style) . '"><v>' . $c['val'] . '</v></c>';
        }
        if ($c['type'] === 'd' && preg_match('/^(\d{4})-(\d{2})-(\d{2})/', (string)$c['val'], $m)) {
            $serial = (int)((gmmktime(0, 0, 0, (int)$m[2], (int)$m[3], (int)$m[1]) - gmmktime(0, 0, 0, 12, 30, 1899)) / 86400);
            $style['numFmt'] = 'dd\.mm\.yyyy';
            return '<c r="' . $r . '" s="' . $this->xf($style) . '"><v>' . $serial . '</v></c>';
        }
        $s = $this->xf($style);
        if ($c['text'] === '') {
            return '<c r="' . $r . '" s="' . $s . '"/>';
        }
        return '<c r="' . $r . '" s="' . $s . '" t="inlineStr"><is><t xml:space="preserve">'
            . htmlspecialchars($c['text'], ENT_XML1 | ENT_SUBSTITUTE, 'UTF-8') . '</t></is></c>';
    }

    /** Формат числа Excel по числу знаков в отображаемом значении («1 188,00» → #,##0.00). */
    private function numFmtFor(string $shown): string
    {
        if (str_contains($shown, '.')) {
            return 'General';                      // {$x:num} с точкой — показываем как есть
        }
        $dec = str_contains($shown, ',') ? strlen(substr($shown, strrpos($shown, ',') + 1)) : 0;
        return '#,##0' . ($dec > 0 ? '.' . str_repeat('0', $dec) : '');
    }

    private function styleOf(array $c): array
    {
        $st = $c['style'];
        $size = $this->css($st, 'font-size');
        $bg = $this->css($st, 'background-color');
        if ($bg !== null && preg_match('/^#([0-9a-f]{3})$/i', $bg, $m)) {
            $bg = '#' . $m[1][0] . $m[1][0] . $m[1][1] . $m[1][1] . $m[1][2] . $m[1][2];
        }
        return [
            'bold'  => str_contains($st, 'font-weight:bold') || str_contains($st, 'font-weight: bold'),
            'size'  => $size !== null ? round((float)$size * 0.75 + 2) : 11,   // px → pt, +2 как в прототипе: читаемее на экране
            'align' => in_array($this->css($st, 'text-align'), ['left', 'right', 'center'], true) ? $this->css($st, 'text-align') : 'left',
            'bg'    => ($bg !== null && preg_match('/^#[0-9a-f]{6}$/i', $bg)) ? strtoupper(substr($bg, 1)) : null,
            'wrap'  => $bg !== null && $c['span'] === 1,        // ячейки шапки таблицы переносят текст
        ];
    }

    private function xf(array $s): int
    {
        $s += ['bold' => false, 'size' => 11, 'align' => 'left', 'bg' => null, 'wrap' => false, 'numFmt' => null];
        $fk = 'f' . ($s['bold'] ? 'b' : '') . $s['size'];   // префикс: числовые ключи PHP превращает в int и array_search(strict) не находит
        $this->fonts[$fk] ??= ['bold' => $s['bold'], 'size' => $s['size']];
        $fi = array_search($fk, array_keys($this->fonts), true);
        $gi = 0;
        if ($s['bg'] !== null) {
            $this->fills['c' . $s['bg']] ??= $s['bg'];
            $gi = array_search('c' . $s['bg'], array_keys($this->fills), true) + 2;   // 0,1 — служебные заливки Excel
        }
        $ni = 0;
        if ($s['numFmt'] !== null) {
            $this->numFmts[$s['numFmt']] ??= 164 + count($this->numFmts);
            $ni = $this->numFmts[$s['numFmt']];
        }
        $key = "x$fi|$gi|$ni|{$s['align']}|" . (int)$s['wrap'];
        if (!isset($this->xfs[$key])) {
            $this->xfs[$key] = ['font' => $fi, 'fill' => $gi, 'numFmt' => $ni, 'align' => $s['align'], 'wrap' => $s['wrap']];
        }
        return array_search($key, array_keys($this->xfs), true);
    }

    private function ref(int $row, int $col): string
    {
        $n = $col + 1; $l = '';
        while ($n > 0) { $m = ($n - 1) % 26; $l = chr(65 + $m) . $l; $n = intdiv($n - 1, 26); }
        return $l . $row;
    }

    private function stylesXml(): string
    {
        $fonts = '';
        foreach ($this->fonts as $f) {
            $fonts .= '<font>' . ($f['bold'] ? '<b/>' : '') . '<sz val="' . $f['size'] . '"/><name val="Calibri"/></font>';
        }
        $fills = '<fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill>';
        foreach ($this->fills as $rgb) {
            $fills .= '<fill><patternFill patternType="solid"><fgColor rgb="FF' . $rgb . '"/><bgColor indexed="64"/></patternFill></fill>';
        }
        $nf = '';
        foreach ($this->numFmts as $code => $id) {
            $nf .= '<numFmt numFmtId="' . $id . '" formatCode="' . htmlspecialchars((string)$code, ENT_XML1) . '"/>';
        }
        $xfs = '';
        foreach ($this->xfs as $x) {
            $xfs .= '<xf numFmtId="' . $x['numFmt'] . '" fontId="' . $x['font'] . '" fillId="' . $x['fill'] . '" borderId="0" xfId="0"'
                . ($x['numFmt'] ? ' applyNumberFormat="1"' : '') . ' applyFont="1" applyFill="1" applyAlignment="1">'
                . '<alignment horizontal="' . $x['align'] . '" vertical="center"' . ($x['wrap'] ? ' wrapText="1"' : '') . '/></xf>';
        }
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . ($nf ? '<numFmts count="' . count($this->numFmts) . '">' . $nf . '</numFmts>' : '')
            . '<fonts count="' . count($this->fonts) . '">' . $fonts . '</fonts>'
            . '<fills count="' . (count($this->fills) + 2) . '">' . $fills . '</fills>'
            . '<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
            . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            . '<cellXfs count="' . count($this->xfs) . '">' . $xfs . '</cellXfs>'
            . '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
            . '</styleSheet>';
    }

    private function zip(string $sheet): string
    {
        $tmp = tempnam(sys_get_temp_dir(), 'pf2x');
        $z = new ZipArchive();
        if ($z->open($tmp, ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('HtmlToXlsx: cannot create zip');
        }
        $ns = 'http://schemas.openxmlformats.org/';
        $z->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Types xmlns="' . $ns . 'package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
            . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
            . '</Types>');
        $z->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="' . $ns . 'package/2006/relationships">'
            . '<Relationship Id="rId1" Type="' . $ns . 'officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            . '</Relationships>');
        $z->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<workbook xmlns="' . $ns . 'spreadsheetml/2006/main" xmlns:r="' . $ns . 'officeDocument/2006/relationships">'
            . '<sheets><sheet name="Report" sheetId="1" r:id="rId1"/></sheets></workbook>');
        $z->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="' . $ns . 'package/2006/relationships">'
            . '<Relationship Id="rId1" Type="' . $ns . 'officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
            . '<Relationship Id="rId2" Type="' . $ns . 'officeDocument/2006/relationships/styles" Target="styles.xml"/>'
            . '</Relationships>');
        $z->addFromString('xl/styles.xml', $this->stylesXml());
        $z->addFromString('xl/worksheets/sheet1.xml', $sheet);
        $z->close();
        $bytes = (string)file_get_contents($tmp);
        @unlink($tmp);
        return $bytes;
    }
}
