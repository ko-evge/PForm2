<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

class ReportEngineTest extends TestCase
{
    private function engine(string $html): ReportEngine
    {
        return (new ReportEngine)->loadFromHtml($html);
    }

    // =========================================================================
    // renderBlock — базовый рендер
    // =========================================================================

    public function testRenderBlockSubstitutesVars(): void
    {
        $gen = $this->engine('<tr><td>{data}</td><td>{$name}</td><td>{$qty}</td></tr>');
        $html = $gen->renderBlock('data', ['name' => 'Product A', 'qty' => '42']);
        $this->assertStringContainsString('Product A', $html);
        $this->assertStringContainsString('42', $html);
    }

    public function testValuesAreHtmlEscapedByDefault(): void
    {
        $gen = $this->engine('<tr><td>{data}</td><td>{$name}</td></tr>');
        $html = $gen->renderBlock('data', ['name' => '<script>alert(1)</script> & "x"']);
        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringContainsString('&lt;script&gt;', $html);
        $this->assertStringContainsString('&amp;', $html);
    }

    public function testRawFlagInsertsTrustedHtml(): void
    {
        $gen = $this->engine('<tr><td>{data}</td><td>{$logo:raw}</td><td>{$name}</td></tr>');
        $html = $gen->renderBlock('data', ['logo' => '<img src="x.png">', 'name' => '<img src="y.png">']);
        $this->assertStringContainsString('<img src="x.png">', $html);
        $this->assertStringNotContainsString('<img src="y.png">', $html);
    }

    public function testRenderBlockUnknownNameReturnsEmpty(): void
    {
        $gen  = $this->engine('<tr><td>{data}</td><td>{$x}</td></tr>');
        $html = $gen->renderBlock('nosuchblock', ['x' => 'v']);
        $this->assertSame('', $html);
    }

    public function testHasBlock(): void
    {
        $gen = $this->engine('<tr><td>{title}</td><td>x</td></tr>');
        $this->assertTrue($gen->hasBlock('title'));
        $this->assertFalse($gen->hasBlock('footer'));
    }

    // =========================================================================
    // Аккумуляторы — SUM(N) синтаксис
    // =========================================================================

    public function testAccumulatorSumNAccumulates(): void
    {
        $gen = $this->engine('<tr><td>{data}</td><td>{$amount:SUM(1)}</td></tr>');
        $gen->renderBlock('data', ['amount' => '100']);
        $gen->renderBlock('data', ['amount' => '50']);
        $this->assertEqualsWithDelta(150.0, $gen->getAcc('amount', 1), 0.001);
    }

    public function testSumOutputAutoResets(): void
    {
        // {$SUM($v,1)} при выводе автоматически сбрасывает аккумулятор
        $gen = $this->engine('
            <tr><td>{item}</td><td>{$v:SUM(1)}</td></tr>
            <tr><td>{footer}</td><td>{$SUM($v,1):f2}</td></tr>
        ');
        $gen->renderBlock('item', ['v' => '100']);
        $gen->renderBlock('item', ['v' => '200']);

        $html = $gen->renderBlock('footer', []);
        $this->assertStringContainsString('300', $html);

        // После вывода — аккумулятор сброшен
        $this->assertEqualsWithDelta(0.0, $gen->getAcc('v', 1), 0.001);
    }

    public function testSumNAccumulatesNLevels(): void
    {
        // SUM(3) = накапливать в qty[1], qty[2] и qty[3] одновременно
        $gen = $this->engine('<tr><td>{item}</td><td>{$qty:SUM(3),z}</td></tr>');
        $gen->renderBlock('item', ['qty' => '10']);
        $gen->renderBlock('item', ['qty' => '20']);
        $this->assertEqualsWithDelta(30.0, $gen->getAcc('qty', 1), 0.001);
        $this->assertEqualsWithDelta(30.0, $gen->getAcc('qty', 2), 0.001);
        $this->assertEqualsWithDelta(30.0, $gen->getAcc('qty', 3), 0.001);
    }

    public function testSumNLeveledReset(): void
    {
        // SUM(3): при выводе {$SUM($v,1)} сбрасывается v[1], но v[2] и v[3] остаются
        $gen = $this->engine('
            <tr><td>{item}</td><td>{$v:SUM(3)}</td></tr>
            <tr><td>{sub}</td><td>{$SUM($v,1):f2}</td></tr>
        ');
        $gen->renderBlock('item', ['v' => '100']);
        $gen->renderBlock('item', ['v' => '50']);
        $gen->renderBlock('sub', []);   // выводит v[1]=150, сбрасывает v[1]

        $this->assertEqualsWithDelta(0.0,   $gen->getAcc('v', 1), 0.001);  // сброшен
        $this->assertEqualsWithDelta(150.0, $gen->getAcc('v', 2), 0.001);  // остался
        $this->assertEqualsWithDelta(150.0, $gen->getAcc('v', 3), 0.001);  // остался
    }

    public function testPopAccResetsToZero(): void
    {
        $gen = $this->engine('<tr><td>{data}</td><td>{$v:SUM(1)}</td></tr>');
        $gen->renderBlock('data', ['v' => '42']);
        $val = $gen->popAcc('v', 1);
        $this->assertEqualsWithDelta(42.0, $val, 0.001);
        $this->assertEqualsWithDelta(0.0, $gen->getAcc('v', 1), 0.001);
    }

    public function testResetAcc(): void
    {
        $gen = $this->engine('<tr><td>{data}</td><td>{$v:SUM(1)}</td></tr>');
        $gen->renderBlock('data', ['v' => '99']);
        $gen->resetAcc('v', 1);
        $this->assertEqualsWithDelta(0.0, $gen->getAcc('v', 1), 0.001);
    }

    // =========================================================================
    // Паттерн master-detail с SUM
    // =========================================================================

    public function testGroupFooterPatternWithSumN(): void
    {
        // SUM(2) = 2 уровня: price[1] (подгруппа) и price[2] (итого)
        $gen = $this->engine('
            <tr><td>{item}</td><td>{$name}</td><td>{$price:SUM(2)}</td></tr>
            <tr><td>{gfooter}</td><td>{$label}</td><td>{$SUM($price,1):f2}</td></tr>
        ');

        $gen->renderBlock('item', ['name' => 'A', 'price' => '100']);
        $gen->renderBlock('item', ['name' => 'B', 'price' => '200']);

        // gfooter выводит и сбрасывает price[1], price[2] остаётся
        $html = $gen->renderBlock('gfooter', ['label' => 'Group 1']);
        $this->assertStringContainsString('300', $html);

        $this->assertEqualsWithDelta(0.0,   $gen->getAcc('price', 1), 0.001);  // сброшен
        $this->assertEqualsWithDelta(300.0, $gen->getAcc('price', 2), 0.001);  // итого растёт
    }

    public function testSumOutputDoesNotResetHigherLevels(): void
    {
        // SUM(2) → при выводе {$SUM($v,1)} сбрасывается только v[1]
        $gen = $this->engine('
            <tr><td>{item}</td><td>{$v:SUM(2)}</td></tr>
            <tr><td>{sub}</td><td>{$SUM($v,1)}</td></tr>
        ');
        $gen->renderBlock('item', ['v' => '50']);
        $gen->renderBlock('sub', []);
        $this->assertEqualsWithDelta(0.0,  $gen->getAcc('v', 1), 0.001);
        $this->assertEqualsWithDelta(50.0, $gen->getAcc('v', 2), 0.001);
    }

    // =========================================================================
    // Флаг z — подавление нулей
    // =========================================================================

    public function testZeroSuppression(): void
    {
        $gen  = $this->engine('<tr><td>{data}</td><td>{$val:z}</td></tr>');
        $html = $gen->renderBlock('data', ['val' => '0.00']);
        $this->assertStringNotContainsString('0.00', $html);
        $this->assertStringNotContainsString('0', $html);
    }

    public function testNonZeroNotSuppressed(): void
    {
        $gen  = $this->engine('<tr><td>{data}</td><td>{$val:z}</td></tr>');
        $html = $gen->renderBlock('data', ['val' => '42']);
        $this->assertStringContainsString('42', $html);
    }

    // =========================================================================
    // Флаг s — подавление повторов
    // =========================================================================

    public function testRepeatSuppression(): void
    {
        $gen = $this->engine('<tr><td>{data}</td><td>{$company:s}</td></tr>');
        $gen->renderBlock('data', ['company' => 'Alpha']);
        $html2 = $gen->renderBlock('data', ['company' => 'Alpha']);
        $this->assertStringContainsString('—', $html2);
    }

    public function testRepeatSuppressionResetsOnDifferentValue(): void
    {
        $gen = $this->engine('<tr><td>{data}</td><td>{$company:s}</td></tr>');
        $gen->renderBlock('data', ['company' => 'Alpha']);
        $gen->renderBlock('data', ['company' => 'Alpha']);
        $html = $gen->renderBlock('data', ['company' => 'Beta']);
        $this->assertStringContainsString('Beta', $html);
    }

    // =========================================================================
    // Пагинация
    // =========================================================================

    public function testPageEndTriggersAfterPageFull(): void
    {
        $gen = $this->engine('<tr><td>{data}</td><td>{$x}</td></tr>');
        $gen->setPageSize(3);

        $gen->renderBlock('data', ['x' => '1']);
        $this->assertFalse($gen->pageEnd);

        $gen->renderBlock('data', ['x' => '2']);
        $this->assertFalse($gen->pageEnd);

        $gen->renderBlock('data', ['x' => '3']);
        $this->assertTrue($gen->pageEnd);
        $this->assertSame(0, $gen->linesLeft);
    }

    public function testNewPageResetsState(): void
    {
        $gen = $this->engine('<tr><td>{data}</td><td>{$x}</td></tr>');
        $gen->setPageSize(2);

        $gen->renderBlock('data', ['x' => '1']);
        $gen->renderBlock('data', ['x' => '2']);
        $this->assertTrue($gen->pageEnd);

        $gen->newPage();
        $this->assertFalse($gen->pageEnd);
        $this->assertTrue($gen->pageStart);   // новая страница открыта
        $this->assertSame(2, $gen->linesLeft);
        $this->assertSame(2, $gen->pageNumber);
    }

    public function testPageStartClearsOnFirstRender(): void
    {
        $gen = $this->engine('<tr><td>{data}</td><td>{$x}</td></tr>');
        $gen->setPageSize(2);
        $gen->renderBlock('data', ['x' => '1']);
        $gen->renderBlock('data', ['x' => '2']);
        $gen->newPage();

        $this->assertTrue($gen->pageStart);
        $gen->renderBlock('data', ['x' => '3']);  // первый рендер после newPage
        $this->assertFalse($gen->pageStart);
    }

    // =========================================================================
    // lineNumber
    // =========================================================================

    public function testLineNumberIncrements(): void
    {
        $gen = $this->engine('<tr><td>{data}</td><td>{$x}</td></tr>');
        $this->assertSame(0, $gen->lineNumber);
        $gen->renderBlock('data', ['x' => '1']);
        $this->assertSame(1, $gen->lineNumber);
        $gen->renderBlock('data', ['x' => '2']);
        $this->assertSame(2, $gen->lineNumber);
    }

    // =========================================================================
    // rowNumber — ручное управление
    // =========================================================================

    public function testRowNumberIsManual(): void
    {
        $gen = $this->engine('<tr><td>{data}</td><td>{$__rownum__}</td></tr>');

        $gen->rowNumber = 0;
        $gen->rowNumber++;
        $html = $gen->renderBlock('data', []);
        $this->assertStringContainsString('1', $html);

        $gen->rowNumber++;
        $html = $gen->renderBlock('data', []);
        $this->assertStringContainsString('2', $html);
    }

    // =========================================================================
    // checkBreak — аналог P_BREAK из PFORM
    // =========================================================================

    public function testCheckBreakFirstCallReturnsFalse(): void
    {
        $gen = $this->engine('<tr><td>{data}</td><td>{$x}</td></tr>');
        $this->assertFalse($gen->checkBreak(1, 'Alpha'));
    }

    public function testCheckBreakReturnsTrueOnChange(): void
    {
        $gen = $this->engine('<tr><td>{data}</td><td>{$x}</td></tr>');
        $gen->checkBreak(1, 'Alpha');
        $this->assertFalse($gen->checkBreak(1, 'Alpha'));   // то же значение
        $this->assertTrue($gen->checkBreak(1, 'Beta'));     // изменилось
    }

    public function testCheckBreakMultipleBreakIds(): void
    {
        $gen = $this->engine('<tr><td>{data}</td><td>{$x}</td></tr>');
        $gen->checkBreak(1, 'Alpha');
        $gen->checkBreak(2, 'X');

        $this->assertFalse($gen->checkBreak(1, 'Alpha'));
        $this->assertTrue($gen->checkBreak(1, 'Beta'));    // break 1 сменился

        $this->assertFalse($gen->checkBreak(2, 'X'));      // break 2 не менялся
    }

    public function testCheckBreakGroupPattern(): void
    {
        // Типичный паттерн: накопить итог группы, при смене — вывести и сбросить
        $gen = $this->engine('
            <tr><td>{item}</td><td>{$name}</td><td>{$amount:SUM(1)}</td></tr>
            <tr><td>{gfooter}</td><td>{$group}</td><td>{$SUM($amount,1):f2}</td></tr>
        ');

        $rows = [
            ['group' => 'A', 'name' => 'a1', 'amount' => '100'],
            ['group' => 'A', 'name' => 'a2', 'amount' => '50'],
            ['group' => 'B', 'name' => 'b1', 'amount' => '200'],
        ];

        $output = '';
        $lastGroup = null;
        foreach ($rows as $row) {
            if ($gen->checkBreak(1, $row['group'])) {
                $output .= $gen->renderBlock('gfooter', ['group' => $lastGroup]);
            }
            $lastGroup = $row['group'];
            $gen->rowNumber++;
            $output .= $gen->renderBlock('item', $row);
        }
        $output .= $gen->renderBlock('gfooter', ['group' => $lastGroup]);

        // Подвал группы A = 150, группы B = 200
        $this->assertStringContainsString('150', $output);
        $this->assertStringContainsString('200', $output);
    }

    // =========================================================================
    // config-блок
    // =========================================================================

    public function testConfigPageSize(): void
    {
        $gen = $this->engine('
            <tr><td>config</td><td>pagesize = 5</td></tr>
            <tr><td>{data}</td><td>{$x}</td></tr>
        ');
        $this->assertSame(5, $gen->linesLeft);
    }

    public function testSetPageSizeOverridesConfig(): void
    {
        $gen = $this->engine('
            <tr><td>config</td><td>pagesize = 5</td></tr>
            <tr><td>{data}</td><td>{$x}</td></tr>
        ');
        $gen->setPageSize(10);
        $this->assertSame(10, $gen->linesLeft);
    }

    // =========================================================================
    // Форматирование
    // =========================================================================

    public function testDateFormat(): void
    {
        $gen  = $this->engine('<tr><td>{data}</td><td>{$dt:date}</td></tr>');
        $html = $gen->renderBlock('data', ['dt' => '2025-12-31']);
        $this->assertStringContainsString('31.12.2025', $html);
    }

    public function testNumberFormat(): void
    {
        $gen  = $this->engine('<tr><td>{data}</td><td>{$n:f2}</td></tr>');
        $html = $gen->renderBlock('data', ['n' => '1234.5']);
        $this->assertStringContainsString('1 234,50', $html);
    }

    // =========================================================================
    // getBlockNames
    // =========================================================================

    public function testGetBlockNames(): void
    {
        $gen = $this->engine('
            <tr><td>{title}</td><td>x</td></tr>
            <tr><td>{/}</td></tr>
            <tr><td>{data}</td><td>{$v}</td></tr>
            <tr><td>{/}</td></tr>
        ');
        $names = $gen->getBlockNames();
        $this->assertContains('title', $names);
        $this->assertContains('data', $names);
        $this->assertCount(2, $names);
    }

    // =========================================================================
    // print() — алиас echo renderBlock + onSub
    // =========================================================================

    public function testPrintOutputsHtml(): void
    {
        $gen = $this->engine('<tr><td>{data}</td><td>{$name}</td></tr>');
        ob_start();
        $gen->print('data', ['name' => 'TestProduct']);
        $out = ob_get_clean();
        $this->assertStringContainsString('TestProduct', $out);
    }

    public function testOnSubMasterDetail(): void
    {
        $gen = $this->engine('
            <tr><td>{data}</td><td>{$name}</td></tr>
            <tr><td>{/}</td></tr>
            <tr><td>{subhdr}</td><td>Serial numbers</td></tr>
            <tr><td>{/}</td></tr>
            <tr><td>{subdata}</td><td>{$serial}</td></tr>
            <tr><td>{/}</td></tr>
        ');

        $serials = [
            ['serial' => 'SN001'],
            ['serial' => 'SN002'],
        ];

        $gen->onSub('data', 'subhdr', 'subdata', fn($row) => $serials);

        ob_start();
        $gen->print('data', ['name' => 'Product A']);
        $out = ob_get_clean();

        $this->assertStringContainsString('Product A',    $out);
        $this->assertStringContainsString('Serial numbers', $out);
        $this->assertStringContainsString('SN001',        $out);
        $this->assertStringContainsString('SN002',        $out);
    }

    public function testOnSubEmptyCallbackSkipsSubBlocks(): void
    {
        $gen = $this->engine('
            <tr><td>{data}</td><td>{$name}</td></tr>
            <tr><td>{/}</td></tr>
            <tr><td>{subhdr}</td><td>Header</td></tr>
            <tr><td>{/}</td></tr>
            <tr><td>{subdata}</td><td>{$x}</td></tr>
            <tr><td>{/}</td></tr>
        ');

        $gen->onSub('data', 'subhdr', 'subdata', fn($row) => []);

        ob_start();
        $gen->print('data', ['name' => 'Item']);
        $out = ob_get_clean();

        $this->assertStringContainsString('Item',   $out);
        $this->assertStringNotContainsString('Header', $out);
    }

    // =========================================================================
    // onStartPage — авто-повтор заголовка колонок
    // =========================================================================

    public function testOnStartPageAutoRepeatsHeader(): void
    {
        $gen = $this->engine('
            <tr><td>{colheads}</td><td>Column A</td><td>Column B</td></tr>
            <tr><td>{/}</td></tr>
            <tr><td>{data}</td><td>{$v}</td></tr>
            <tr><td>{/}</td></tr>
        ');
        $gen->setPageSize(2);
        $gen->onStartPage('colheads');

        ob_start();
        $gen->print('colheads', []);        // первый раз — вручную
        $gen->print('data', ['v' => '1']);
        $gen->print('data', ['v' => '2']);  // pageEnd = true после этого

        $gen->newPage();
        $gen->print('data', ['v' => '3']);  // pageStart → авто-повтор colheads
        $out = ob_get_clean();

        // Column A должен появиться дважды: вручную + авто после newPage
        $this->assertSame(2, substr_count($out, 'Column A'));
        $this->assertStringContainsString('3', $out);
    }

    // =========================================================================
    // Баг маркерной строки — не должна попадать в вывод
    // =========================================================================

    public function testMarkerRowNotInOutput(): void
    {
        // Шаблон с отдельными строками маркера и содержимого (реальный формат)
        $html = implode("\n", [
            '<table>',
            '<tr><td>{data}</td><td></td></tr>',         // маркерная строка — не в вывод
            '<tr><td></td><td>{$name}</td></tr>',         // строка данных
            '<tr><td>{/}</td><td></td></tr>',
            '</table>',
        ]);
        $gen  = (new ReportEngine)->loadFromHtml($html);
        $out  = $gen->renderBlock('data', ['name' => 'Test']);

        // В выводе должна быть только одна <tr> (строка данных), не две
        $this->assertSame(1, substr_count($out, '<tr'));
        $this->assertStringContainsString('Test', $out);
    }

    public function testBlockRowsCountExcludesMarkerRow(): void
    {
        // 1 строка данных → blockRows = 1, не 2
        $html = implode("\n", [
            '<table>',
            '<tr><td>{data}</td><td></td></tr>',
            '<tr><td></td><td>{$v}</td></tr>',
            '<tr><td>{/}</td><td></td></tr>',
            '</table>',
        ]);
        $gen = (new ReportEngine)->loadFromHtml($html);
        $gen->setPageSize(3);

        $gen->renderBlock('data', ['v' => '1']);
        $this->assertSame(2, $gen->linesLeft);  // 3 - 1 = 2 (не 3 - 2 = 1)
    }
}
