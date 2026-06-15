<?php

declare(strict_types=1);

require_once __DIR__ . '/../ReportEngine/src/TemplateCompiler.php';
require_once __DIR__ . '/../ReportEngine/src/ReportEngine.php';

// =========================================================================
// Чтение tab-separated файлов
// =========================================================================

function readTsv(string $path): array
{
    $lines   = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    $headers = str_getcsv(array_shift($lines), "\t");
    $rows    = [];
    foreach ($lines as $line) {
        $vals   = array_map('trim', str_getcsv($line, "\t"));
        $rows[] = array_combine($headers, $vals);
    }
    return $rows;
}

$documents = readTsv(__DIR__ . '/DOK.txt');
$allLines  = readTsv(__DIR__ . '/OPR.txt');

// Группируем строки по документу
$linesByDoc = [];
foreach ($allLines as $line) {
    $linesByDoc[$line['nm_zps']][] = $line;
}

// =========================================================================
// Параметры
// =========================================================================

$period = '01.01.2005 — 31.12.2005';

$opNames = [
    '1' => 'Приход',    '2' => 'Расход',  '3' => 'Перемещение',
    '4' => 'Корректировка', '5' => 'Инвентаризация',
    '6' => 'Возврат',   '7' => 'Списание',
];

// =========================================================================
// Движок PForm2 — чистый стиль PFORM:
//   движок отслеживает состояние страницы → мы решаем что печатать
//
// Аккумуляторы в шаблоне:
//   SUM(1) = кол-во по документу   (сбрасывается при {$SUM(1)} в {docfooter})
//   SUM(2) = кол-во итого          (сбрасывается при {$SUM(2)} в {total})
//   SUM(3) = сумма по документу    (сбрасывается при {$SUM(3)} в {docfooter})
//   SUM(4) = сумма итого           (сбрасывается при {$SUM(4)} в {total})
// =========================================================================

$gen = (new ReportEngine)->loadFromHtml(
    (string)file_get_contents(__DIR__ . '/template.html')
);

// =========================================================================
// Генерация отчёта
// =========================================================================

header('Content-Type: text/html; charset=utf-8');

echo $gen->startDocument();
echo $gen->renderBlock('title', ['period' => $period]);

$docCount = 0;

foreach ($documents as $doc) {
    $lines = $linesByDoc[$doc['nm_zp']] ?? [];
    if (empty($lines)) {
        continue;
    }
    $docCount++;

    // Шапка документа
    echo $gen->renderBlock('dochdr', [
        'kd_dk'    => $doc['kd_dk'],
        'dt_dk'    => $doc['dt_dk'],
        'op_name'  => $opNames[$doc['kd_op']] ?? "Операция #{$doc['kd_op']}",
        'supplier' => $doc['supplier'] ?: "Поставщик #{$doc['nm_zp']}",
    ]);

    echo $gen->renderBlock('colhdr', []);

    // Строки документа
    $gen->rowNumber = 0;
    foreach ($lines as $line) {
        $gen->rowNumber++;
        $line['ed_iz'] = $line['ed_iz'] ?: 'шт';
        $line['im_tb'] = $line['im_tb'] ?: ($line['kd_st'] ?: '—');
        echo $gen->renderBlock('item', $line);
        // {$kol_op:SUM(1),SUM(2)} и {$sm_op:SUM(3),SUM(4)} накапливают автоматически
    }

    // Подвал документа:
    // {$SUM(1)} и {$SUM(3)} выводятся и автоматически сбрасываются
    // Аккумуляторы 2 и 4 продолжают накапливаться для итога
    echo $gen->renderBlock('docfooter', [
        'kd_dk'   => $doc['kd_dk'],
        'doc_cnt' => $gen->rowNumber,
    ]);
}

// Итог по всему отчёту:
// {$SUM(2)} и {$SUM(4)} выводятся и сбрасываются автоматически
echo $gen->renderBlock('total', [
    'doc_count' => $docCount,
]);

echo $gen->endDocument();
