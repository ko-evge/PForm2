<?php

declare(strict_types=1);

/**
 * Создаёт template.xlsx — шаблон отчёта в формате маркер-колонка.
 *
 * Структура:
 *   Колонка A  — имя блока (маркер, стрипается при экспорте в HTML)
 *   Колонки B-F — содержимое шаблона с плейсхолдерами
 *
 * После создания:
 *   libreoffice --headless --convert-to html template.xlsx
 *   → template.html готов для PForm2 ReportEngine
 */

// ── Простой XLSX-строитель на ZipArchive ─────────────────────────────────────

class SimpleXlsx
{
    private array $rows    = [];
    private array $strings = [];
    private array $strIdx  = [];
    private array $colWidths = [];

    /** Добавить строку. null = пустая ячейка. */
    public function addRow(array $cells, int $style = 0): void
    {
        $rowCells = [];
        foreach ($cells as $i => $cell) {
            $rowCells[] = ['v' => $cell, 's' => $style, 'col' => $i];
            if ($cell !== null) {
                $len = mb_strlen((string)$cell);
                $this->colWidths[$i] = max($this->colWidths[$i] ?? 8, min($len, 60));
            }
        }
        $this->rows[] = $rowCells;
    }

    public function save(string $path): void
    {
        file_put_contents($path, $this->build());
    }

    private function si(string $s): int
    {
        if (!isset($this->strIdx[$s])) {
            $this->strIdx[$s] = count($this->strings);
            $this->strings[]  = $s;
        }
        return $this->strIdx[$s];
    }

    private function colLetter(int $idx): string
    {
        $idx++;
        $l = '';
        while ($idx > 0) {
            $idx--;
            $l   = chr(65 + $idx % 26) . $l;
            $idx = intdiv($idx, 26);
        }
        return $l;
    }

    private function build(): string
    {
        $tmp = sys_get_temp_dir() . '/mkxlsx_' . uniqid();
        mkdir($tmp); mkdir($tmp . '/xl'); mkdir($tmp . '/xl/worksheets');
        mkdir($tmp . '/_rels'); mkdir($tmp . '/xl/_rels');

        // ── sheet1.xml ───────────────────────────────────────────────────────
        $sheetRows = [];
        foreach ($this->rows as $ri => $row) {
            $rowNum  = $ri + 1;
            $cells   = [];
            foreach ($row as $cell) {
                $col = $this->colLetter($cell['col']);
                $ref = $col . $rowNum;
                $v   = $cell['v'];
                $s   = $cell['s'];
                if ($v === null) continue;
                if (is_numeric($v) && !str_contains((string)$v, '{$')) {
                    $cells[] = "<c r=\"$ref\" s=\"$s\"><v>" . htmlspecialchars((string)$v, ENT_XML1) . "</v></c>";
                } else {
                    $si = $this->si((string)$v);
                    $cells[] = "<c r=\"$ref\" t=\"s\" s=\"$s\"><v>$si</v></c>";
                }
            }
            if ($cells) {
                $sheetRows[] = "<row r=\"$rowNum\">" . implode('', $cells) . "</row>";
            }
        }

        $cols = '';
        foreach ($this->colWidths as $i => $w) {
            $n = $i + 1;
            $cols .= "<col min=\"$n\" max=\"$n\" width=\"$w\" customWidth=\"1\"/>";
        }
        $colsXml = $cols ? "<cols>$cols</cols>" : '';

        file_put_contents($tmp . '/xl/worksheets/sheet1.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">
  ' . $colsXml . '
  <sheetData>' . implode('', $sheetRows) . '</sheetData>
</worksheet>');

        // ── sharedStrings.xml ────────────────────────────────────────────────
        $si = array_map(fn($s) =>
            '<si><t xml:space="preserve">' . htmlspecialchars($s, ENT_XML1 | ENT_QUOTES) . '</t></si>',
            $this->strings
        );
        file_put_contents($tmp . '/xl/sharedStrings.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"
     count="' . count($this->strings) . '" uniqueCount="' . count($this->strings) . '">'
    . implode('', $si) . '</sst>');

        // ── styles.xml ───────────────────────────────────────────────────────
        // Style indices:
        //   0 = normal
        //   1 = bold (block names / group headers)
        //   2 = bold + blue fill (ReportTitle, DocHeader)
        //   3 = bold + grey fill (ColHeader)
        //   4 = bold + green fill (DocFooter)
        //   5 = bold + orange fill (ReportSummary)
        //   6 = right-aligned number
        file_put_contents($tmp . '/xl/styles.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">
  <numFmts count="1"><numFmt numFmtId="164" formatCode="#,##0.00"/></numFmts>
  <fonts count="2">
    <font><sz val="10"/><name val="Calibri"/></font>
    <font><b/><sz val="10"/><name val="Calibri"/></font>
  </fonts>
  <fills count="7">
    <fill><patternFill patternType="none"/></fill>
    <fill><patternFill patternType="gray125"/></fill>
    <fill><patternFill patternType="solid"><fgColor rgb="FFDCE6F1"/></patternFill></fill>
    <fill><patternFill patternType="solid"><fgColor rgb="FFE0E0E0"/></patternFill></fill>
    <fill><patternFill patternType="solid"><fgColor rgb="FFEBF1DE"/></patternFill></fill>
    <fill><patternFill patternType="solid"><fgColor rgb="FFFFC000"/></patternFill></fill>
    <fill><patternFill patternType="solid"><fgColor rgb="FFFFFFCC"/></patternFill></fill>
  </fills>
  <borders count="2">
    <border><left/><right/><top/><bottom/></border>
    <border>
      <left style="thin"><color rgb="FFAAAAAA"/></left>
      <right style="thin"><color rgb="FFAAAAAA"/></right>
      <top style="thin"><color rgb="FFAAAAAA"/></top>
      <bottom style="thin"><color rgb="FFAAAAAA"/></bottom>
    </border>
  </borders>
  <cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>
  <cellXfs count="7">
    <xf numFmtId="0"   fontId="0" fillId="0" borderId="1" xfId="0"/>
    <xf numFmtId="0"   fontId="1" fillId="0" borderId="1" xfId="0"/>
    <xf numFmtId="0"   fontId="1" fillId="2" borderId="1" xfId="0"/>
    <xf numFmtId="0"   fontId="1" fillId="3" borderId="1" xfId="0"/>
    <xf numFmtId="0"   fontId="1" fillId="4" borderId="1" xfId="0"/>
    <xf numFmtId="0"   fontId="1" fillId="5" borderId="1" xfId="0"/>
    <xf numFmtId="164" fontId="0" fillId="6" borderId="1" xfId="0"><alignment horizontal="right"/></xf>
  </cellXfs>
</styleSheet>');

        // ── workbook.xml ─────────────────────────────────────────────────────
        file_put_contents($tmp . '/xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"
          xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">
  <sheets><sheet name="Template" sheetId="1" r:id="rId1"/></sheets>
</workbook>');

        file_put_contents($tmp . '/xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
  <Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>
  <Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/sharedStrings" Target="sharedStrings.xml"/>
  <Relationship Id="rId3" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>
</Relationships>');

        file_put_contents($tmp . '/_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
  <Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>
</Relationships>');

        file_put_contents($tmp . '/[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">
  <Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>
  <Default Extension="xml"  ContentType="application/xml"/>
  <Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>
  <Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>
  <Override PartName="/xl/sharedStrings.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sharedStrings+xml"/>
  <Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>
</Types>');

        // ── ZIP ──────────────────────────────────────────────────────────────
        $zipFile = $tmp . '.xlsx';
        $zip = new ZipArchive();
        $zip->open($zipFile, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS)
        );
        foreach ($it as $f) {
            if ($f->isFile()) {
                $zip->addFile($f->getPathname(), substr($f->getPathname(), strlen($tmp) + 1));
            }
        }
        $zip->close();

        $data = file_get_contents($zipFile);
        foreach ($it as $f) { if ($f->isFile()) @unlink($f->getPathname()); }
        foreach (array_reverse(iterator_to_array(
            new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST
            )
        )) as $f) { if ($f->isDir()) @rmdir($f->getPathname()); }
        @rmdir($tmp);
        @unlink($zipFile);

        return $data;
    }
}

// ── Стили ────────────────────────────────────────────────────────────────────
const S_NORMAL   = 0;
const S_BOLD     = 1;
const S_TITLE    = 2;   // синий фон
const S_COLHEAD  = 3;   // серый фон
const S_FOOTER   = 4;   // зелёный фон
const S_SUMMARY  = 5;   // оранжевый фон
const S_NUMBER   = 6;   // правое выравнивание + формат числа

// ── Шаблон ───────────────────────────────────────────────────────────────────
//
// Колонки:
//   A  — маркер блока (стрипается LibreOffice при экспорте → PForm2 игнорирует)
//   B  — №  / описание документа / "Итого..."
//   C  — Наименование товара / информация о документе
//   D  — Единица измерения
//   E  — Количество
//   F  — Сумма

// Вспомогательная функция: закрыть блок + добавить пустую строку-разделитель
function closeBlock(SimpleXlsx $x): void {
    $x->addRow(['{/}', null, null, null, null, null], S_BOLD);
    $x->addRow([null, null, null, null, null, null]);  // пустая строка между блоками — игнорируется
}

$x = new SimpleXlsx();

// Колонки: A = маркер блока  B = №/описание  C = Наименование  D = Ед.  E = Кол-во  F = Сумма
//
// Аккумуляторы (привязаны к полям):
//   kol_op[1] = кол-во по документу  → {$SUM($kol_op,1)} в {docfooter}
//   kol_op[2] = кол-во итого         → {$SUM($kol_op,2)} в {total}
//   sm_op[1]  = сумма по документу   → {$SUM($sm_op,1)}  в {docfooter}
//   sm_op[2]  = сумма итого          → {$SUM($sm_op,2)}  в {total}

// ── {title} — заголовок отчёта ───────────────────────────────────────────────
$x->addRow(['{title}', null, null, null, null, null], S_TITLE);
$x->addRow([null, 'Отчёт по документам за период: {$period}', null, null, null, null], S_TITLE);
closeBlock($x);

// ── {dochdr} — шапка каждого документа ──────────────────────────────────────
$x->addRow(['{dochdr}', null, null, null, null, null], S_BOLD);
$x->addRow([null, 'Документ № {$kd_dk}  от {$dt_dk:date}  |  {$op_name}  |  {$supplier}', null, null, null, null], S_BOLD);
closeBlock($x);

// ── {colhdr} — заголовки колонок ─────────────────────────────────────────────
$x->addRow(['{colhdr}', null, null, null, null, null], S_COLHEAD);
$x->addRow([null, '№', 'Наименование', 'Ед.', 'Кол-во', 'Сумма'], S_COLHEAD);
closeBlock($x);

// ── {item} — строка товара ───────────────────────────────────────────────────
// kol_op: SUM(2) → копи в kol_op[1] (по документу) и kol_op[2] (итого)
// sm_op:  SUM(2) → копи в sm_op[1]  (по документу) и sm_op[2]  (итого)
$x->addRow(['{item}', null, null, null, null, null], S_NORMAL);
$x->addRow([null, '{$__rownum__}', '{$im_tb}', '{$ed_iz}', '{$kol_op:SUM(2),f4,z}', '{$sm_op:SUM(2),f2,z}'], S_NORMAL);
closeBlock($x);

// ── {docfooter} — итог документа ─────────────────────────────────────────────
// {$SUM($kol_op,1)} → кол-во по документу, выводит и обнуляет kol_op[1]
// {$SUM($sm_op,1)}  → сумма по документу,  выводит и обнуляет sm_op[1]
$x->addRow(['{docfooter}', null, null, null, null, null], S_FOOTER);
$x->addRow([null, 'Итого по документу № {$kd_dk} ({$doc_cnt} строк):', null, null, '{$SUM($kol_op,1):f4,z}', '{$SUM($sm_op,1):f2,z}'], S_FOOTER);
closeBlock($x);

// ── {total} — итог всего отчёта ──────────────────────────────────────────────
// {$SUM($kol_op,2)} → кол-во итого, выводит kol_op[2]
// {$SUM($sm_op,2)}  → сумма итого,  выводит sm_op[2]
$x->addRow(['{total}', null, null, null, null, null], S_SUMMARY);
$x->addRow([null, 'ИТОГО ПО ОТЧЁТУ: {$doc_count} документов', null, null, '{$SUM($kol_op,2):f4,z}', '{$SUM($sm_op,2):f2,z}'], S_SUMMARY);
$x->addRow(['{/}', null, null, null, null, null], S_BOLD);

$out = __DIR__ . '/template.xlsx';
$x->save($out);
echo "Создан: $out\n";
echo "Теперь выполни:\n";
echo "  libreoffice --headless --convert-to html --outdir " . __DIR__ . " $out\n";
