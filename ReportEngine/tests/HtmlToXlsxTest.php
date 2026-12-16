<?php
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../src/HtmlToXlsx.php';

/** Конвертер HTML отчёта в XLSX и типизированные ячейки движка. */
class HtmlToXlsxTest extends TestCase
{
    protected function tearDown(): void
    {
        ReportEngine::$typedCells = false;
    }

    private function sheetXml(string $xlsx): string
    {
        $tmp = tempnam(sys_get_temp_dir(), 'tx');
        file_put_contents($tmp, $xlsx);
        $z = new ZipArchive();
        $this->assertTrue($z->open($tmp));
        $xml = $z->getFromName('xl/worksheets/sheet1.xml');
        $z->close();
        unlink($tmp);
        return $xml;
    }

    private function tbl(string $name, array $rows): string
    {
        $h = '<table class="pf2-blk blk-' . $name . '">';
        foreach ($rows as $cells) {
            $h .= '<tr>';
            foreach ($cells as [$w, $content, $extra]) {
                $h .= '<td' . $extra . ' style="width:' . $w . 'px">' . $content . '</td>';
            }
            $h .= '</tr>';
        }
        return $h . '</table>';
    }

    public function testTypedCellsOffByDefault(): void
    {
        $gen = (new ReportEngine())->loadFromHtml('<table><tr><td>{item}</td><td></td></tr><tr><td></td><td>{$q:f2}</td></tr><tr><td>{/}</td><td></td></tr></table>');
        $this->assertStringNotContainsString('data-v', $gen->renderBlock('item', ['q' => '1234.5']));
    }

    public function testTypedCellsWhenEnabled(): void
    {
        ReportEngine::$typedCells = true;
        $gen = (new ReportEngine())->loadFromHtml('<table><tr><td>{item}</td><td></td></tr><tr><td></td><td>{$q:f2}</td></tr><tr><td>{/}</td><td></td></tr></table>');
        $out = $gen->renderBlock('item', ['q' => '1234.5']);
        $this->assertStringContainsString('data-t="n" data-v="1234.5"', $out);
        $this->assertStringContainsString('1 234,50', $out);
    }

    public function testNumberBecomesNumberAndDateBecomesSerial(): void
    {
        $html = $this->tbl('data', [[
            [100, 'Item', ''],
            [60, '<span data-t="n" data-v="1234.5">1 234,50</span>', ''],
            [80, '<span data-t="d" data-v="2026-07-31">31.07.2026</span>', ''],
        ]]);
        $xml = $this->sheetXml(HtmlToXlsx::convert($html));
        $this->assertStringContainsString('<v>1234.5</v>', $xml);          // число, не текст
        $this->assertStringContainsString('<v>46234</v>', $xml);           // 2026-07-31 как серийная дата Excel
    }

    public function testBlocksOfDifferentWidthShareOneGrid(): void
    {
        // 3 поля и 6 полей на одной ширине: границы 3-польного блока совпадают с границами 6-польного
        $html = $this->tbl('head', [[[100, 'A', ''], [100, 'B', ''], [100, 'C', '']]])
              . $this->tbl('data', [[[50, '1', ''], [50, '2', ''], [50, '3', ''], [50, '4', ''], [50, '5', ''], [50, '6', '']]]);
        $xml = $this->sheetXml(HtmlToXlsx::convert($html));
        $this->assertSame(6, substr_count($xml, '<col '));                 // 6 мелких колонок
        $this->assertSame(3, substr_count($xml, '<mergeCell '));           // каждое поле шапки = 2 мелких
    }

    public function testPrintOnlyBlocksAndRepeatedHeadsSkipped(): void
    {
        $head = $this->tbl('colheads', [[[50, 'H', '']]]);
        $html = $head . $this->tbl('data', [[[50, 'row', '']]]) . $this->tbl('page-footer', [[[50, 'FOOT', '']]]) . $head;
        $xml = $this->sheetXml(HtmlToXlsx::convert($html));
        $this->assertStringNotContainsString('FOOT', $xml);
        $this->assertSame(1, substr_count($xml, '>H<'));
        $this->assertSame(2, substr_count($xml, '<row '));
    }

    public function testTextIsEscapedAndNumericLookingTextStaysText(): void
    {
        $html = $this->tbl('data', [[[50, '001', ''], [50, 'a &lt;b&gt; &amp; c', '']]]);
        $xml = $this->sheetXml(HtmlToXlsx::convert($html));
        $this->assertStringContainsString('>001<', $xml);                  // код с нулями не превращается в число
        $this->assertStringContainsString('a &lt;b&gt; &amp; c', $xml);
    }

    public function testNumFlagKeepsDisplayAndTypesCell(): void
    {
        ReportEngine::$typedCells = true;
        $gen = (new ReportEngine())->loadFromHtml('<table><tr><td>{item}</td><td></td></tr><tr><td></td><td>{$q:num}</td></tr><tr><td>{/}</td><td></td></tr></table>');
        $out = $gen->renderBlock('item', ['q' => '1.5']);
        $this->assertStringContainsString('data-t="n" data-v="1.5">1.5<', $out);   // показ не изменился
        ReportEngine::$typedCells = false;
        $this->assertStringNotContainsString('data-v', (new ReportEngine())->loadFromHtml('<table><tr><td>{item}</td><td></td></tr><tr><td></td><td>{$q:num}</td></tr><tr><td>{/}</td><td></td></tr></table>')->renderBlock('item', ['q' => '1.5']));
    }

    public function testDiagnoseFindsBlockThatDoesNotFitTheGrid(): void
    {
        // таблица 6 колонок (короткий режим) и итог с ширинами полного режима — прежняя ошибка реестров
        $html = $this->tbl('data', [[[60, 'a', ''], [70, 'b', ''], [200, 'c', ''], [70, 'd', ''], [80, 'e', ''], [80, 'f', '']]])
              . $this->tbl('group-subtotal', [[[245, 'x', ''], [59, 'y', ''], [133, 'z', ''], [75, 'u', ''], [78, 'v', '']]]);
        $d = HtmlToXlsx::diagnose($html);
        $this->assertArrayHasKey('group-subtotal', $d);
        $this->assertArrayNotHasKey('data', $d);
    }

    public function testDiagnoseIsQuietWhenBlocksAlign(): void
    {
        $html = $this->tbl('data', [[[60, 'a', ''], [70, 'b', ''], [200, 'c', ''], [70, 'd', ''], [80, 'e', ''], [80, 'f', '']]])
              . $this->tbl('subtotal', [[[330, 'x', ''], [70, 'y', ''], [80, 'u', ''], [80, 'v', '']]]);
        $this->assertSame([], HtmlToXlsx::diagnose($html));
    }

    public function testBlocksInOneSharedTableAreSupportedToo(): void
    {
        // режим движка по умолчанию: блоки — <tbody class="blk-имя"> внутри одной <table>
        $html = '<table><tbody class="blk-data"><tr><td style="width:100px">A</td><td style="width:100px">B</td></tr></tbody>'
              . '<tbody class="blk-total"><tr><td style="width:200px">T</td></tr></tbody></table>';
        $xml = $this->sheetXml(HtmlToXlsx::convert($html));
        $this->assertSame(2, substr_count($xml, '<row '));
        $this->assertSame(1, substr_count($xml, '<mergeCell '));
    }
}
