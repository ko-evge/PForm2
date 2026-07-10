<?php

declare(strict_types=1);

/**
 * TextTemplateParser — парсер текстовых шаблонов для матричных принтеров
 *
 * Синтаксис:
 *   {block_name}...{/block_name}      — определение блока
 *   {setfr font_code}                  — установить шрифт для всей формы
 *   {field_name font_code}             — шрифт для конкретного поля
 *   {block_name font_code}             — шрифт для блока
 *   {$field_name}                      — плейсхолдер поля
 *
 * Коды шрифтов:
 *   B — Bold (жирный) — двойная печать
 *   U — Underline (подчеркнутый)
 *   D — Double-height (двойная высота)
 *   N — Normal (обычный)
 */
class TextTemplateParser
{
    private string $template;
    private array $blocks = [];
    private array $fontRules = [];  // Правила форматирования
    private string $defaultFont = 'N';
    private array $prevValues = [];  // Предыдущие значения полей для подавления дубликатов
    private string $columnSeparator = '';  // Разделитель колонок ('|', ' ' или пусто)

    public function __construct(string $filePath)
    {
        if (!file_exists($filePath)) {
            throw new \Exception("Template file not found: $filePath");
        }

        $this->template = file_get_contents($filePath);
        $this->parse();
    }

    private function parse(): void
    {
        // Парсить {setfr font} команды
        if (preg_match_all('/\{setfr\s+(\w+)\}/i', $this->template, $matches)) {
            $this->defaultFont = $matches[1][0];
        }

        // Парсить блоки {block_name}...{/block_name}
        $pattern = '/\{(\w+)\}(.*?)\{\/\1\}/s';
        preg_match_all($pattern, $this->template, $matches, PREG_SET_ORDER);

        foreach ($matches as $match) {
            $blockName = $match[1];
            $blockContent = $match[2];

            // Проверить, есть ли команда шрифта для блока
            $font = $this->defaultFont;
            if (preg_match('/\{' . $blockName . '\s+(\w+)\}/', $this->template, $fontMatch)) {
                $font = $fontMatch[1];
            }

            $this->blocks[$blockName] = [
                'content' => $blockContent,
                'font' => $font,
            ];
        }
    }

    /**
     * Получить список всех блоков
     */
    public function getBlocks(): array
    {
        return array_keys($this->blocks);
    }

    /**
     * Проверить наличие блока
     */
    public function hasBlock(string $name): bool
    {
        return isset($this->blocks[$name]);
    }

    /**
     * Получить содержимое блока с заменой плейсхолдеров
     * Поддерживает форматирование: {$field:L20}, {$field:R5,z}, {$field:dup}
     */
    public function renderBlock(string $blockName, array $data = []): string
    {
        if (!isset($this->blocks[$blockName])) {
            throw new \Exception("Block not found: $blockName");
        }

        $content = $this->blocks[$blockName]['content'];
        $font = $this->blocks[$blockName]['font'];

        // Заменить плейсхолдеры {$field_name:format}
        foreach ($data as $key => $value) {
            // Парсить плейсхолдер: {$field_name:L20,z} или {$field_name:dup}
            $pattern = '/\{\$' . preg_quote($key) . '(?::([^}]*))?\}/';

            if (preg_match($pattern, $content, $matches)) {
                $format = $matches[1] ?? '';

                // Получить значение с учётом форматирования
                $formattedValue = $this->formatValue($key, $value, $format);

                // Применить шрифт
                $fieldFont = $font;
                if (!empty($format) && preg_match('/[BUD]/', $format)) {
                    $fieldFont = preg_replace('/[^BUD]/', '', $format)[0] ?? 'N';
                }

                $formattedValue = $this->applyFont($formattedValue, $fieldFont);

                // Заменить в контенте. preg_replace() трактует '$' и '\' в строке
                // замены как обратные ссылки ($1, \1...) — значение вроде "Цена $100"
                // рендерилось как "Цена 0" (preg_replace съедал "$1" как несуществующую
                // группу). preg_replace_callback() подставляет значение буквально.
                $content = preg_replace_callback(
                    $pattern,
                    static fn() => $formattedValue,
                    $content,
                    1
                );
            } else {
                // Старый формат без параметров {$field_name}
                $placeholder = '{$' . $key . '}';
                $valueStr = (string) $value;
                $formattedValue = $this->applyFont($valueStr, $font);
                $content = str_replace($placeholder, $formattedValue, $content);
            }
        }

        // Применить форматирование всего блока если нужно
        if ($font !== 'N') {
            $content = $this->applyFont($content, $font);
        }

        // Очистить неиспользованные плейсхолдеры
        $content = preg_replace('/\{\$\w+(?::[^}]*)?\}/', '', $content);

        return $content;
    }

    /**
     * Форматировать значение согласно формату
     * Форматы: L20 (left 20), R5 (right 5), z (suppress zero), dup (suppress duplicate), B (bold/жирный)
     */
    private function formatValue(string $fieldName, mixed $value, string $format): string
    {
        $valueStr = (string) $value;
        $isBold = false;

        // Проверить жирность
        if (strpos($format, 'B') !== false) {
            $isBold = true;
        }

        // Проверить подавление нулей
        if (strpos($format, 'z') !== false) {
            if ($value == 0 || $value === 0.0 || empty($value)) {
                return '';
            }
        }

        // Проверить подавление дубликатов
        if (strpos($format, 'dup') !== false) {
            if (isset($this->prevValues[$fieldName]) &&
                $this->prevValues[$fieldName] === $value) {
                return '';
            }
            $this->prevValues[$fieldName] = $value;
        } else {
            // Обновить предыдущее значение для следующего вызова
            $this->prevValues[$fieldName] = $value;
        }

        // Парсить формат выравнивания: L20, R10, C15
        if (preg_match('/([LRC])(\d+)/', $format, $match)) {
            $alignment = $match[1];
            $width = (int) $match[2];

            // Обрезать или дополнить значение
            $valueStr = $this->padValue($valueStr, $width, $alignment);
        }

        // Применить жирность (двойная печать)
        if ($isBold) {
            $valueStr = $this->applyBold($valueStr);
        }

        return $valueStr;
    }

    /**
     * Применить жирность — ESC-коды для матричного принтера
     * ESC E = включить жирный (double-strike)
     * ESC F = выключить жирный
     *
     * Работает на всех матричных принтерах (Epson, Star, Okidata и т.д.)
     */
    private function applyBold(string $text): string
    {
        // ESC E (0x1B 0x45) — включить жирный режим
        // ESC F (0x1B 0x46) — выключить жирный режим
        return "\x1BE" . $text . "\x1BF";
    }

    /**
     * Выровнять значение в заданной ширине
     * L = left-aligned, R = right-aligned, C = centered
     */
    private function padValue(string $value, int $width, string $alignment): string
    {
        $len = mb_strlen($value);

        if ($len >= $width) {
            // Обрезать если длиннее
            return mb_substr($value, 0, $width);
        }

        $padding = $width - $len;

        switch ($alignment) {
            case 'L':  // Left-aligned
                return $value . str_repeat(' ', $padding);
            case 'R':  // Right-aligned
                return str_repeat(' ', $padding) . $value;
            case 'C':  // Centered
                $leftPad = intdiv($padding, 2);
                $rightPad = $padding - $leftPad;
                return str_repeat(' ', $leftPad) . $value . str_repeat(' ', $rightPad);
            default:
                return $value;
        }
    }

    /**
     * Установить разделитель колонок
     */
    public function setColumnSeparator(string $separator = '|'): void
    {
        $this->columnSeparator = $separator;
    }

    /**
     * Сбросить состояние дубликатов (при новой странице или группе)
     */
    public function resetDuplicateState(): void
    {
        $this->prevValues = [];
    }

    /**
     * Применить форматирование к тексту (для целых блоков)
     * B — Bold (жирный через ESC-коды)
     * U — Underline (подчеркивание)
     * D — Double-height (двойная высота)
     */
    private function applyFont(string $text, string $font): string
    {
        $lines = explode("\n", $text);
        $result = [];

        foreach ($lines as $line) {
            switch (strtoupper($font)) {
                case 'B':  // Bold — ESC-коды для жирного
                    $result[] = "\x1BE" . $line . "\x1BF";
                    break;

                case 'U':  // Underline — подчеркивание
                    $result[] = $line;
                    // Создать строку подчеркивания (заменить символы на подчеркивания)
                    $underline = preg_replace('/[^ ]/', '_', $line);
                    $result[] = $underline;
                    break;

                case 'D':  // Double-height — двойная высота (пустая строка между)
                    $result[] = $line;
                    $result[] = '';
                    break;

                case 'N':  // Normal
                default:
                    $result[] = $line;
                    break;
            }
        }

        return implode("\n", $result);
    }

    /**
     * Получить исходный шаблон
     */
    public function getTemplate(): string
    {
        return $this->template;
    }

    /**
     * Получить тип шаблона
     */
    public function getType(): string
    {
        return 'text';
    }
}
