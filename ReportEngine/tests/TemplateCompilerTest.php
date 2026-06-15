<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

class TemplateCompilerTest extends TestCase
{
    // =========================================================================
    // parseHtmlBlocks — маркер-колонка, новый формат {blockname}
    // =========================================================================

    public function testMarkerColumnBraceFormat(): void
    {
        $html = '
            <tr><td>{title}</td><td>Заголовок</td></tr>
            <tr><td>{item}</td><td>{$product}</td><td>{$amount}</td></tr>
            <tr><td></td><td>{$qty}</td><td>{$price}</td></tr>
            <tr><td>{footer}</td><td>Итого:</td><td>{$SUM(1)}</td></tr>
        ';

        [$blocks] = TemplateCompiler::parseHtmlBlocks($html);

        $this->assertArrayHasKey('title',  $blocks);
        $this->assertArrayHasKey('item',   $blocks);
        $this->assertArrayHasKey('footer', $blocks);
    }

    public function testCloseMarkerEndsBlock(): void
    {
        // {/} закрывает блок; строки после {/} до следующего {block} игнорируются
        $html = '
            <tr><td>{header}</td><td></td></tr>
            <tr><td></td><td>Title row</td></tr>
            <tr><td>{/}</td><td></td></tr>
            <tr><td></td><td>This row is outside any block — must be ignored</td></tr>
            <tr><td>{footer}</td><td></td></tr>
            <tr><td></td><td>Footer row</td></tr>
            <tr><td>{/}</td><td></td></tr>
        ';

        [$blocks] = TemplateCompiler::parseHtmlBlocks($html);

        $this->assertArrayHasKey('header', $blocks);
        $this->assertArrayHasKey('footer', $blocks);
        $this->assertStringContainsString('Title row', $blocks['header']);
        $this->assertStringNotContainsString('outside any block', $blocks['header']);
        $this->assertStringContainsString('Footer row', $blocks['footer']);
    }

    public function testCloseMarkerNotIncludedInContent(): void
    {
        // Строка {/} сама не попадает в контент блока
        $html = '
            <tr><td>{data}</td><td></td></tr>
            <tr><td></td><td>{$name}</td></tr>
            <tr><td>{/}</td><td></td></tr>
        ';

        [$blocks] = TemplateCompiler::parseHtmlBlocks($html);

        $this->assertStringNotContainsString('{/}', $blocks['data']);
        $this->assertStringContainsString('name', $blocks['data']);
    }

    public function testBlockMarkerRowNotIncludedInContent(): void
    {
        // Строка {blockname} сама не попадает в контент (Option B)
        $html = '
            <tr><td>{item}</td><td></td></tr>
            <tr><td></td><td>{$product}</td></tr>
            <tr><td>{/}</td><td></td></tr>
        ';

        [$blocks] = TemplateCompiler::parseHtmlBlocks($html);

        $this->assertStringNotContainsString('{item}', $blocks['item']);
        $this->assertStringContainsString('product', $blocks['item']);
    }

    public function testMarkerColumnLegacyPlainName(): void
    {
        // Обратная совместимость: голое имя без {} тоже работает
        $html = '
            <tr><td>header</td><td>Заголовок</td></tr>
            <tr><td>data</td><td>{$name}</td></tr>
        ';

        [$blocks] = TemplateCompiler::parseHtmlBlocks($html);

        $this->assertArrayHasKey('header', $blocks);
        $this->assertArrayHasKey('data', $blocks);
    }

    public function testMarkerColumnMultiRowBlock(): void
    {
        // Option B: маркер на своей строке, несколько строк контента, {/} закрывает
        $html = '
            <tr><td>{item}</td><td></td></tr>
            <tr><td></td><td>{$name}</td></tr>
            <tr><td></td><td>{$address}</td></tr>
            <tr><td></td><td>{$phone}</td></tr>
            <tr><td>{/}</td><td></td></tr>
        ';

        [$blocks] = TemplateCompiler::parseHtmlBlocks($html);

        $this->assertCount(1, $blocks);
        $this->assertArrayHasKey('item', $blocks);
        $this->assertStringContainsString('name',    $blocks['item']);
        $this->assertStringContainsString('address', $blocks['item']);
        $this->assertStringContainsString('phone',   $blocks['item']);
    }

    public function testMarkerColumnStripsFirstCell(): void
    {
        // Option B: маркер на своей строке, контент на следующей
        $html = '
            <tr><td>{item}</td><td></td></tr>
            <tr><td></td><td>{$product}</td><td>{$price}</td></tr>
            <tr><td>{/}</td><td></td></tr>
        ';

        [$blocks] = TemplateCompiler::parseHtmlBlocks($html);

        // Маркерная ячейка не попадает в контент
        $this->assertStringNotContainsString('{item}', $blocks['item']);
        $this->assertStringContainsString('product', $blocks['item']);
    }

    public function testCyrillicInFirstCellIsNotMarker(): void
    {
        $html = '
            <tr><td>{title}</td><td></td></tr>
            <tr><td>Продукт</td><td>{$name}</td></tr>
            <tr><td>{/}</td><td></td></tr>
        ';

        [$blocks] = TemplateCompiler::parseHtmlBlocks($html);

        // Кириллица — не маркер, строка добавляется к title
        $this->assertCount(1, $blocks);
        $this->assertArrayHasKey('title', $blocks);
    }

    public function testNumberInFirstCellIsNotMarker(): void
    {
        $html = '
            <tr><td>{title}</td><td>Заголовок</td></tr>
            <tr><td>123</td><td>{$value}</td></tr>
        ';

        [$blocks] = TemplateCompiler::parseHtmlBlocks($html);

        $this->assertCount(1, $blocks);
    }

    // =========================================================================
    // parseHtmlBlocks — legacy comment-формат
    // =========================================================================

    public function testLegacyCommentFormat(): void
    {
        $html = '
            <tr><comment>header</comment></tr>
            <tr><td>{$title}</td></tr>
            <tr><comment>data</comment></tr>
            <tr><td>{$name}</td></tr>
        ';

        [$blocks] = TemplateCompiler::parseHtmlBlocks($html);

        $this->assertArrayHasKey('header', $blocks);
        $this->assertArrayHasKey('data', $blocks);
    }

    public function testAutodetectLegacyVsMarkerColumn(): void
    {
        $legacy = '<tr><comment>block</comment></tr><tr><td>data</td></tr>';
        $marker = '<tr><td>{block}</td><td>data</td></tr>';

        [$legacyBlocks] = TemplateCompiler::parseHtmlBlocks($legacy);
        [$markerBlocks] = TemplateCompiler::parseHtmlBlocks($marker);

        $this->assertArrayHasKey('block', $legacyBlocks);
        $this->assertArrayHasKey('block', $markerBlocks);
    }

    // =========================================================================
    // compileTemplate — плейсхолдеры
    // =========================================================================

    public function testCompilePlainField(): void
    {
        $chunks = TemplateCompiler::compileTemplate('<td>{$name}</td>');

        $found = false;
        foreach ($chunks as $chunk) {
            if (is_array($chunk) && $chunk['name'] === 'name') {
                $found = true;
                break;
            }
        }
        $this->assertTrue($found, 'Плейсхолдер {$name} не найден');
    }

    public function testCompileAccumulatorSumN(): void
    {
        // SUM(1) = накапливать в 1 уровень: acc [1]
        $chunks = TemplateCompiler::compileTemplate('<td>{$amount:SUM(1),f2}</td>');

        $found = false;
        foreach ($chunks as $chunk) {
            if (is_array($chunk) && $chunk['name'] === 'amount') {
                $this->assertSame([1], $chunk['acc']);
                $this->assertSame('f', $chunk['fmt']);
                $found = true;
                break;
            }
        }
        $this->assertTrue($found, '{$amount:SUM(1),f2} не распознан');
    }

    public function testSumNAccumulatesMultipleLevels(): void
    {
        // SUM(3) = накапливать в 3 уровня: acc [1, 2, 3]
        $chunks = TemplateCompiler::compileTemplate('<td>{$qty:SUM(3),f4,z}</td>');

        $found = false;
        foreach ($chunks as $chunk) {
            if (is_array($chunk) && $chunk['name'] === 'qty') {
                $this->assertSame([1, 2, 3], $chunk['acc']);
                $this->assertTrue($chunk['z']);
                $found = true;
                break;
            }
        }
        $this->assertTrue($found, '{$qty:SUM(3)} не распознан');
    }

    public function testSumNTwoLevels(): void
    {
        // SUM(2) = накапливать в 2 уровня: acc [1, 2]
        $chunks = TemplateCompiler::compileTemplate('<td>{$amount:SUM(2),f2}</td>');

        $found = false;
        foreach ($chunks as $chunk) {
            if (is_array($chunk) && $chunk['name'] === 'amount') {
                $this->assertSame([1, 2], $chunk['acc']);
                $found = true;
                break;
            }
        }
        $this->assertTrue($found);
    }

    public function testCompileSumOutputPlaceholder(): void
    {
        // {$SUM($amount,1):f2} — вывести аккумулятор 1 поля amount и сбросить
        $chunks = TemplateCompiler::compileTemplate('<td>{$SUM($amount,1):f2}</td>');

        $found = false;
        foreach ($chunks as $chunk) {
            if (is_array($chunk) && isset($chunk['sum_of_field']) && $chunk['sum_of_field'] === 'amount') {
                $this->assertSame(1, $chunk['sum_of_level']);
                $this->assertSame('f', $chunk['fmt']);
                $this->assertSame(2, $chunk['precision']);
                $found = true;
                break;
            }
        }
        $this->assertTrue($found, '{$SUM($amount,1):f2} не распознан');
    }

    public function testCompileSumOutputIsInteger(): void
    {
        $chunks = TemplateCompiler::compileTemplate('{$SUM($qty,3)}');

        foreach ($chunks as $chunk) {
            if (is_array($chunk) && isset($chunk['sum_of_level'])) {
                $this->assertIsInt($chunk['sum_of_level']);
                $this->assertSame(3, $chunk['sum_of_level']);
                $this->assertSame('qty', $chunk['sum_of_field']);
                return;
            }
        }
        $this->fail('{$SUM($qty,3)} не найден');
    }

    // =========================================================================
    // parseFlags — числовые аккумуляторы
    // =========================================================================

    public function testParseFlagsSumOneLevel(): void
    {
        // SUM(1) = 1 уровень = только acc 1
        $chunk = TemplateCompiler::parseFlags('amount', 'SUM(1),f2');

        $this->assertSame([1], $chunk['acc']);
        $this->assertSame('f', $chunk['fmt']);
        $this->assertSame(2, $chunk['precision']);
    }

    public function testParseFlagsSumThreeLevels(): void
    {
        // SUM(3) = 3 уровня = acc 1, 2, 3
        $chunk = TemplateCompiler::parseFlags('price', 'SUM(3)');

        $this->assertSame([1, 2, 3], $chunk['acc']);
    }

    public function testParseFlagsSumNoDuplicates(): void
    {
        // SUM(2),SUM(3) — acc = [1,2,3] без дублей
        $chunk = TemplateCompiler::parseFlags('v', 'SUM(2),SUM(3)');

        $this->assertSame([1, 2, 3], $chunk['acc']);
    }

    public function testParseFlagsZeroSuppression(): void
    {
        $chunk = TemplateCompiler::parseFlags('qty', 'z');

        $this->assertTrue($chunk['z']);
        $this->assertFalse($chunk['s']);
    }

    public function testParseFlagsRepeatSuppression(): void
    {
        $chunk = TemplateCompiler::parseFlags('company', 's');

        $this->assertTrue($chunk['s']);
    }

    // =========================================================================
    // isZero / normalizeNumericValue
    // =========================================================================

    public function testIsZeroVariants(): void
    {
        $this->assertTrue(TemplateCompiler::isZero('0'));
        $this->assertTrue(TemplateCompiler::isZero('0.00'));
        $this->assertTrue(TemplateCompiler::isZero('0,00'));
        $this->assertTrue(TemplateCompiler::isZero(''));
        $this->assertFalse(TemplateCompiler::isZero('1'));
        $this->assertFalse(TemplateCompiler::isZero('0.01'));
    }
}
