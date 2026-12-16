<?php
/**
 * Example: what goes wrong when a block does not share its column edges with the table.
 *
 * The same data is printed twice. The first report ends with a subtotal built on the table's
 * own column edges. The second ends with a subtotal taken from another layout (a different number
 * of columns, other widths): every figure lands under the wrong heading, and in the Excel export it
 * adds extra narrow columns. HtmlToXlsx::diagnose() names the block that does not fit.
 *
 * Run:  php run.php        -> writes example_output.html, example_output.xlsx and prints the diagnosis.
 */
declare(strict_types=1);

require_once __DIR__ . '/../../ReportEngine/src/TemplateCompiler.php';
require_once __DIR__ . '/../../ReportEngine/src/ReportEngine.php';
require_once __DIR__ . '/../../ReportEngine/src/HtmlToXlsx.php';

$rows = [
    ['doc' => 'P-101', 'date' => '2026-12-01', 'company' => 'Northwind Supply',  'qty' => 12,  'cost' => 4.50,  'amount' => 54.00],
    ['doc' => 'P-102', 'date' => '2026-12-03', 'company' => 'Contoso Parts',     'qty' => 40,  'cost' => 1.25,  'amount' => 50.00],
    ['doc' => 'P-103', 'date' => '2026-12-07', 'company' => 'Northwind Supply',  'qty' => 5,   'cost' => 19.90, 'amount' => 99.50],
];
$tot = ['qty' => 57, 'cost' => 25.65, 'amount' => 203.50];

ReportEngine::$typedCells = true;                 // lets the converter see real numbers
$gen = (new ReportEngine())->read(__DIR__ . '/template.html');
// Each block is printed as its own <table>, so its widths are real pixels. In the default mode (one shared
// <table> for the whole report) the browser aligns columns by their number, not by pixels, and blocks with
// a different number of cells would not line up even when their widths are right.
$gen->setBlockTables(true);

$out = '<!DOCTYPE html><html><head><meta charset="utf-8"><title>Column alignment example</title>'
     . '<style>body{font-family:Arial,sans-serif;margin:24px;background:#fff}</style></head><body>'
     . $gen->startDocument();

foreach ([['CORRECT — the subtotal uses the same column edges as the table', 'subtotal_ok'],
          ['WRONG — the subtotal was copied from another layout', 'subtotal_wrong']] as [$caption, $subtotal]) {
    $out .= $gen->renderBlock('caption', ['text' => $caption]);
    $out .= $gen->renderBlock('colheads', []);
    foreach ($rows as $r) {
        $out .= $gen->renderBlock('data', $r);
    }
    $out .= $gen->renderBlock($subtotal, $tot);
}
$out .= $gen->endDocument() . '</body></html>';

file_put_contents(__DIR__ . '/example_output.html', $out);
file_put_contents(__DIR__ . '/example_output.xlsx', HtmlToXlsx::convert($out));

echo "Blocks that do not fit the table's column grid:\n";
$bad = HtmlToXlsx::diagnose($out);
foreach ($bad as $name => $d) {
    echo "  {$name}: {$d['cells']} columns, {$d['width']}px wide, off-grid edges at " . implode(', ', $d['off']) . " px\n";
}
echo $bad ? '' : "  none\n";
