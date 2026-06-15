<?php

declare(strict_types=1);

require_once __DIR__ . '/../ReportEngine/src/TemplateCompiler.php';
require_once __DIR__ . '/../ReportEngine/src/ReportEngine.php';

// =========================================================================
// Sample data
// =========================================================================

$header = [
    'doc_number' => 'INV-2026-0042',
    'doc_date'   => '2026-06-15',
    'supplier'   => 'Accel Thermal Technologies Inc.',
    'warehouse'  => 'Main Warehouse — Building A',
    'order_num'  => 'PO-2026-0017',
    'comment'    => 'Quarterly supply of electronic components',
];

$items = [
    [
        'part_no'     => 'AT-1024-B',
        'description' => 'Thermal Interface Pad 100x100mm',
        'qty'         => '50.0000',
        'unit'        => 'pcs',
        'price'       => '3.50',
        'cost'        => '175.00',
        'total'       => '175.00',
        'serials'     => ['SN-00101', 'SN-00102'],
    ],
    [
        'part_no'     => 'HX-220',
        'description' => 'Heat Exchanger Module HX-220',
        'qty'         => '4.0000',
        'unit'        => 'pcs',
        'price'       => '128.00',
        'cost'        => '512.00',
        'total'       => '512.00',
        'serials'     => ['SN-HX-001', 'SN-HX-002', 'SN-HX-003', 'SN-HX-004'],
    ],
    [
        'part_no'     => 'CP-88-X',
        'description' => 'Copper Pipe 88mm x 3m',
        'qty'         => '20.0000',
        'unit'        => 'm',
        'price'       => '14.75',
        'cost'        => '295.00',
        'total'       => '295.00',
        'serials'     => [],
    ],
    [
        'part_no'     => 'TH-CTRL-V3',
        'description' => 'Temperature Controller Unit V3',
        'qty'         => '2.0000',
        'unit'        => 'pcs',
        'price'       => '220.00',
        'cost'        => '440.00',
        'total'       => '440.00',
        'serials'     => ['SN-TC-9901', 'SN-TC-9902'],
    ],
    [
        'part_no'     => 'INS-FOAM-50',
        'description' => 'Insulation Foam Roll 50mm',
        'qty'         => '100.0000',
        'unit'        => 'm',
        'price'       => '1.20',
        'cost'        => '120.00',
        'total'       => '120.00',
        'serials'     => [],
    ],
];

// Compute totals
$total_qty = array_sum(array_column($items, 'qty'));
$total_sum = array_sum(array_column($items, 'total'));

// =========================================================================
// Render
// =========================================================================

$gen = (new ReportEngine)->loadFromHtml(
    (string) file_get_contents(__DIR__ . '/company_invoice.html')
);

header('Content-Type: text/html; charset=utf-8');

echo $gen->startDocument();

echo $gen->renderBlock('header', $header);
echo $gen->renderBlock('colheads', []);

$gen->rowNumber = 0;
foreach ($items as $item) {
    $gen->rowNumber++;
    echo $gen->renderBlock('data', $item);

    if (!empty($item['serials'])) {
        echo $gen->renderBlock('serialhdr', []);
        foreach ($item['serials'] as $sn) {
            echo $gen->renderBlock('serial', ['part_no_s' => $sn]);
        }
    }
}

echo $gen->renderBlock('endReport', [
    'total_qty' => number_format($total_qty, 4, '.', ''),
    'total_sum' => number_format($total_sum, 2, '.', ''),
]);

echo $gen->endDocument();
