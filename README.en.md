# PForm2 — Report Engine

## User Guide / Руководство пользователя

---

# Chapter 1. Introduction / Глава 1. Введение

## What is PForm2 / Что такое PForm2

PForm2 — движок отчётов, который превращает HTML-шаблон и данные в готовый для печати документ. Шаблон создаётся в визуальном редакторе Editor2 — вы видите таблицу, расставляете поля, форматируете ячейки, и получаете готовый отчёт.

PForm2 is a report engine that turns an HTML template and data into a print-ready document. Templates are designed in the visual Editor2 — you see a table, place fields, format cells, and get a finished report.

## How it works / Как это работает

```
                  ┌──────────────┐
                  │  Editor2     │  ← you design the template here
                  │  (browser)   │     здесь вы создаёте шаблон
                  └──────┬───────┘
                         │ saves
                         ▼
                  ┌──────────────┐
                  │  Template    │  ← .html file with blocks and fields
                  │  (.html)     │     .html файл с блоками и полями
                  └──────┬───────┘
                         │ + data from database
                         ▼
                  ┌──────────────┐
                  │ ReportEngine │  ← PHP engine renders the report
                  │   (PHP)      │     PHP движок рендерит отчёт
                  └──────┬───────┘
                         │
                         ▼
                  ┌──────────────┐
                  │  Output      │  ← printable HTML page
                  │  (HTML)      │     готовая HTML-страница для печати
                  └──────────────┘
```

---

# Chapter 2. Concepts / Глава 2. Основные понятия

## Blocks / Блоки

Отчёт состоит из **блоков**. Каждый блок — это группа строк таблицы, которая выводится в определённый момент. Аналог бэндов (bands) в FastReport.

A report consists of **blocks**. Each block is a group of table rows that prints at a specific moment. Similar to bands in FastReport.

### Standard blocks / Стандартные блоки

| Block | When it prints / Когда выводится |
|---|---|
| `header` | Once at the beginning of the report / Один раз в начале отчёта |
| `colheads` | Column headers. Can repeat on each page / Шапка колонок. Может повторяться на каждой странице |
| `data` | Repeats for each data record / Повторяется для каждой записи данных |
| `endReport` | Once at the end, usually with totals / Один раз в конце, обычно с итогами |
| `pagefooter` | Bottom of each page / Низ каждой страницы |

You can also create custom blocks with any name (`serial`, `groupheader`, `detail`, etc.).

Можно создавать блоки с любым именем (`serial`, `groupheader`, `detail` и т.д.).

## The Marker Column / Колонка-маркер

The first column (column A) in every template is special — it contains block names. **This column is never printed.** It tells the engine where each block starts and ends.

Первая колонка (колонка A) в каждом шаблоне особенная — она содержит имена блоков. **Эта колонка никогда не печатается.** Она указывает движку где начинается и заканчивается каждый блок.

```
Column A          Column B              Column C
──────────────────────────────────────────────────
{header}
                  INVOICE               Date: {$date}
                  Customer: {$customer}
{/}
──────────────────────────────────────────────────
{data}
                  {$item_name}          {$price:f2}
{/}
──────────────────────────────────────────────────
```

- `{blockname}` — starts a block / начинает блок
- `{/}` — ends a block / завершает блок
- Everything between them belongs to the block / Всё между ними принадлежит блоку

> **Important!** Each block is a separate `<table>` in the HTML file. This means each block can have different column count and widths.
>
> **Важно!** Каждый блок — это отдельная `<table>` в HTML-файле. Поэтому блоки могут иметь разное количество и ширину колонок.

## Fields / Поля

Fields are placeholders that get replaced with actual data values. They are written as `{$field_name}`.

Поля — это заглушки, которые заменяются реальными данными. Записываются как `{$field_name}`.

```
{$customer_name}     →  "Acme Corporation"
{$total:f2}          →  "1,234.50"
{$__rownum__}        →  "1", "2", "3", ...
```

---

# Chapter 3. Field Formatting / Глава 3. Форматирование полей

## Syntax / Синтаксис

```
{$field_name:flag1,flag2,...}
```

Flags are added after the colon, separated by commas. / Флаги добавляются после двоеточия, через запятую.

## Numeric formatting / Числовое форматирование

| Flag | Example | Result | Description |
|---|---|---|---|
| `f2` | `{$price:f2}` | `12.50` | 2 decimal places / 2 знака после запятой |
| `f4` | `{$qty:f4}` | `3.0000` | 4 decimal places / 4 знака |
| `f0` | `{$count:f0}` | `150` | No decimals / Без дробной части |

## Display control / Управление отображением

| Flag | Effect / Эффект |
|---|---|
| `z` | Suppress zeros — empty string instead of "0" / Не показывать нули |
| `s` | Suppress repeats — show value only when it changes / Не повторять одинаковые |
| `nowrap` | Never break this field mid-word / Не переносить это поле посимвольно |

Example / Пример:
```
{$group_name:s}     — prints group name only on first row
                      печатает имя группы только на первой строке

{$qty:z,f2}         — "15.00" or "" (not "0.00")
                      "15.00" или "" (не "0.00")

{$title:nowrap}     — long header text stays on one line
                      длинный заголовок не разрывается посимвольно
```

`nowrap` matters because block tables (`setBlockTables(true)`) force
`word-break:break-all` on every cell so long values don't overflow narrow
columns — this can split short labels (titles, codes) mid-character on tight
columns. Apply `nowrap` to the specific fields that must stay intact.
/ `nowrap` нужен потому что блочные таблицы (`setBlockTables(true)`)
форсируют `word-break:break-all` на всех ячейках, чтобы длинные значения не
вылезали за пределы узких колонок — из-за этого короткие подписи (заголовки,
коды) могут разрываться посимвольно на узких колонках. Ставьте `nowrap`
только на те поля, которые должны остаться целыми.

## Text formatting / Текстовое форматирование

| Flag | Effect |
|---|---|
| `upper` | UPPERCASE / Верхний регистр |
| `lower` | lowercase / Нижний регистр |
| `max20` | Truncate to 20 characters / Обрезать до 20 символов |
| `date` | Format as date (DD.MM.YYYY) / Формат даты |
| `datetime` | Format as date+time / Формат дата+время |

## System fields / Системные поля

These fields are filled automatically. / Эти поля заполняются автоматически.

| Field | Value / Значение |
|---|---|
| `{$__rownum__}` | Row number (1, 2, 3...) / Номер строки |
| `{$__page__}` | Page number / Номер страницы |
| `{$__date__}` | Current date / Текущая дата |
| `{$__time__}` | Current time / Текущее время |

---

# Chapter 4. Accumulators (Totals) / Глава 4. Аккумуляторы (итоги)

## What are accumulators / Что такое аккумуляторы

Accumulators automatically sum up field values as data rows are printed. When you need a total at the bottom of the report — accumulators do it for you.

Аккумуляторы автоматически суммируют значения полей по мере печати строк данных. Когда вам нужен итог в конце отчёта — аккумуляторы делают это за вас.

## How to use / Как использовать

### Step 1. Mark fields for accumulation / Шаг 1. Пометить поля для накопления

In the `{data}` block, add `SUM(N)` flag to the field. N is the accumulator level (1, 2, 3...).

В блоке `{data}` добавьте флаг `SUM(N)` к полю. N — уровень аккумулятора (1, 2, 3...).

```
{$qty:SUM(1),f2}       — accumulates qty into level 1
{$amount:SUM(2),f2}    — accumulates amount into levels 1 and 2
```

> `SUM(2)` means: accumulate into level 1 AND level 2 simultaneously.
>
> `SUM(2)` означает: накапливать одновременно в уровень 1 И уровень 2.

### Step 2. Output totals / Шаг 2. Вывести итоги

In the `{endReport}` or footer block, use `{$SUM($field,N)}` to output the accumulated value.

В блоке `{endReport}` или подвале используйте `{$SUM($field,N)}` для вывода накопленного значения.

```
{$SUM($qty,1):f2}      — outputs total qty, resets level 1
{$SUM($amount,1):f2}   — outputs total amount, resets level 1
```

> **Important!** After outputting, the accumulator is automatically reset to zero.
>
> **Важно!** После вывода аккумулятор автоматически сбрасывается в ноль.

## Complete example / Полный пример

```
{data}
  #     Item              Qty          Amount
        {$item}           {$qty:SUM(1),f2}   {$amount:SUM(1),f2}
{/}

{endReport}
  TOTAL:                  {$SUM($qty,1):f2}  {$SUM($amount,1):f2}
{/}
```

If data is: Laptop (2, $1998), Mouse (10, $290), Monitor (3, $1497):

Result:
```
  #     Item              Qty          Amount
  1     Laptop            2.00         1998.00
  2     Mouse             10.00        290.00
  3     Monitor           3.00         1497.00

  TOTAL:                  15.00        3785.00
```

## Multi-level accumulators / Многоуровневые аккумуляторы

Use multiple levels for subtotals within groups. Level 1 resets at group breaks, level 2 keeps the grand total.

Используйте несколько уровней для промежуточных итогов внутри групп. Уровень 1 сбрасывается при смене группы, уровень 2 хранит общий итог.

```
{data}
        {$category:s}    {$item}    {$amount:SUM(2),f2}
{/}

{groupfooter}
        Subtotal:                   {$SUM($amount,1):f2}
{/}

{endReport}
        Grand total:                {$SUM($amount,2):f2}
{/}
```

---

# Chapter 5. Pagination / Глава 5. Разбивка на страницы

## Setting page size / Установка размера страницы

```php
$gen->setPageSize(40);  // 40 data rows per page / 40 строк данных на страницу
```

When data exceeds the page size, the engine automatically starts a new page.

Когда данные превышают размер страницы, движок автоматически начинает новую страницу.

## Repeating headers / Повтор заголовков

To repeat column headers on each new page:

Для повтора шапки колонок на каждой новой странице:

```php
$gen->onStartPage('colheads');
```

Now `colheads` block will be printed at the top of every page.

Теперь блок `colheads` будет печататься вверху каждой страницы.

## Manual page break / Ручной разрыв страницы

```php
$gen->newPage();
```

---

# Chapter 6. Using the Editor2 / Глава 6. Работа с Editor2

## Starting the editor / Запуск редактора

Open in browser: `http://localhost:8000/editor2/index.html`

Открыть в браузере: `http://localhost:8000/editor2/index.html`

## Creating a new template / Создание нового шаблона

### Step 1. Add blocks / Шаг 1. Добавить блоки

1. Click **"Add Block"** in the toolbar
2. Enter the block name (e.g. `header`)
3. The block appears as a separate grid with its own columns

*1. Нажмите **"Add Block"** в панели инструментов
2. Введите имя блока (например, `header`)
3. Блок появится как отдельная таблица со своими колонками*

Repeat for each block you need: `header`, `colheads`, `data`, `endReport`.

Повторите для каждого нужного блока.

### Step 2. Enter content / Шаг 2. Заполнить содержимое

1. Click on a cell
2. Type text or a field placeholder: `{$customer_name}`
3. Press **Enter** to confirm or **Escape** to cancel

*1. Кликните на ячейку
2. Введите текст или поле: `{$customer_name}`
3. Нажмите **Enter** для подтверждения или **Escape** для отмены*

> **Tip:** You can start typing immediately — just click a cell and type. No need to press Enter first.
>
> **Совет:** Можно сразу начинать печатать — кликните на ячейку и набирайте. Не нужно сначала нажимать Enter.

### Step 3. Format cells / Шаг 3. Отформатировать ячейки

Use the formatting toolbar above the grid:

Используйте панель форматирования над таблицей:

- **Bold** (Ctrl+B) / **Italic** (Ctrl+I)
- **Font size** — select from dropdown (8–24px)
- **Alignment** — left, center, right
- **Text color** / **Background color** — pick from palette
- **Borders** — 15 types (top, bottom, left, right, all, none, etc.) with thickness (thin, medium, thick)

### Step 4. Adjust column widths / Шаг 4. Настроить ширину колонок

Drag the column border in the header row left or right.

Перетащите границу колонки в строке заголовка влево или вправо.

> **Note:** Each block has independent columns. If you need the same widths across blocks, use **Link Blocks**.
>
> **Замечание:** У каждого блока свои колонки. Если нужна одинаковая ширина — используйте **Link Blocks**.

### Step 5. Preview / Шаг 5. Предпросмотр

1. Click **"View"** button
2. Paste test data in JSON format into the text area
3. See the rendered report

*1. Нажмите кнопку **"View"**
2. Вставьте тестовые данные в формате JSON
3. Увидите отрендеренный отчёт*

### Step 6. Save / Шаг 6. Сохранить

1. Click **"Save"**
2. Enter file path (e.g. `reports/invoice/invoice.html`)
3. The file is saved to the server

*1. Нажмите **"Save"**
2. Введите путь к файлу (например, `reports/invoice/invoice.html`)
3. Файл сохранён на сервере*

## Editing operations / Операции редактирования

### Rows / Строки

| Action / Действие | How / Как |
|---|---|
| Insert row below / Вставить строку | **Shift+Enter** |
| Delete row / Удалить строку | **Alt+Delete** |
| Move row up/down / Переместить строку | **Alt+Shift+Up/Down** |

### Blocks / Блоки

| Action | How |
|---|---|
| Move block up/down / Переместить блок | **Alt+Up/Down** |
| Link blocks (sync widths) / Связать блоки | **Link Blocks** button |

### Formatting / Форматирование

| Action | How |
|---|---|
| Bold / Жирный | **Ctrl+B** |
| Italic / Курсив | **Ctrl+I** |
| Copy format to row / Скопировать формат на строку | **Fmt → Row** button |

### Undo / Redo / Отмена / Повтор

| Action | How |
|---|---|
| Undo (60 levels) / Отменить | **Ctrl+Z** |
| Redo / Повторить | **Ctrl+Y** |

### Navigation / Навигация

| Key | Action |
|---|---|
| Arrow keys / Стрелки | Move between cells / Перемещение по ячейкам |
| Tab / Shift+Tab | Next/previous cell (cross-block) / Следующая/предыдущая (между блоками) |
| Enter / F2 | Start editing / Начать редактирование |
| Escape | Cancel editing / Отменить редактирование |
| Delete / Backspace | Clear cell / Очистить ячейку |

## Page guide / Направляющая страницы

The dashed vertical line shows the page width boundary:
- **A4 portrait** — 740px
- **A4 landscape** — 1050px

Штриховая вертикальная линия показывает границу ширины страницы.

---

# Chapter 7. Writing a Report Script / Глава 7. Написание PHP-скрипта отчёта

## Minimal example / Минимальный пример

```php
<?php
require_once '/path/to/PForm2/ReportEngine/src/ReportEngine.php';

// 1. Create engine and load template / Создать движок и загрузить шаблон
$gen = new ReportEngine();
$gen->read(__DIR__ . '/my_report.html');
$gen->setBlockTables(true);

// 2. Open document / Открыть документ
echo $gen->startDocument();

// 3. Print header / Напечатать заголовок
echo $gen->renderBlock('header', [
    'title' => 'Monthly Report',
    'date'  => date('d.m.Y'),
]);

// 4. Print data rows / Напечатать строки данных
foreach ($data as $row) {
    $gen->rowNumber++;
    $gen->print('data', $row);
}

// 5. Print footer with totals / Напечатать подвал с итогами
echo $gen->renderBlock('endReport', []);

// 6. Close document / Закрыть документ
echo $gen->endDocument();
```

## With pagination and column headers / С пагинацией и шапкой колонок

```php
$gen = new ReportEngine();
$gen->read(__DIR__ . '/invoice.html');
$gen->setBlockTables(true);
$gen->setPageSize(40);                       // 40 rows per page
if ($gen->hasBlock('colheads'))
    $gen->onStartPage('colheads');           // repeat on each page

echo $gen->startDocument();
echo $gen->renderBlock('header', $headerData);
echo $gen->renderBlock('colheads', []);

foreach ($items as $item) {
    $gen->rowNumber++;
    $gen->print('data', $item);              // auto page break + colheads repeat
}

echo $gen->renderBlock('endReport', []);
echo $gen->endDocument();
```

## With master-detail / С master-detail

```php
// Register sub-detail handler / Зарегистрировать обработчик подчинённых данных
$gen->onSub('data', 'serialhdr', 'serial', function($parentRow) use ($conn) {
    // return detail rows for this parent / вернуть строки для этого родителя
    $stmt = $conn->prepare("SELECT * FROM serials WHERE item_id = ?");
    $stmt->execute([$parentRow['item_id']]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
});

// Now print('data', ...) will automatically render serial rows after each item
```

## With group breaks / С группировкой

```php
foreach ($data as $row) {
    // Check if group changed / Проверить смену группы
    if ($gen->checkBreak(1, $row['category'])) {
        // Print group footer for previous group / Подвал предыдущей группы
        echo $gen->renderBlock('groupfooter', []);
        // Print group header for new group / Заголовок новой группы
        echo $gen->renderBlock('groupheader', ['category' => $row['category']]);
    }

    $gen->rowNumber++;
    $gen->print('data', $row);
}
// Don't forget the last group footer / Не забудьте подвал последней группы
echo $gen->renderBlock('groupfooter', []);
```

## HTML page wrapper / HTML-обёртка страницы

Every report PHP script should output a complete HTML page with print-friendly CSS:

Каждый PHP-скрипт отчёта должен выводить полную HTML-страницу с CSS для печати:

```php
echo '<!DOCTYPE html><html><head><meta charset="utf-8">
<title>My Report</title>
<style>
  body { margin:0; padding:0; background:#e0e0e0 }
  .page { background:#fff; width:800px; margin:20px auto;
          padding:30px 25px; box-shadow:0 2px 8px rgba(0,0,0,.25) }
  @media print {
    body { background:#fff }
    .page { margin:0; padding:15mm; width:auto; box-shadow:none }
  }
</style></head><body><div class="page">';

// ... report output ...

echo '</div></body></html>';
```

---

# Chapter 8. ReportEngine Reference / Глава 8. Справочник ReportEngine

## Template loading / Загрузка шаблона

| Method | Description |
|---|---|
| `read($path)` | Load template from file / Загрузить шаблон из файла |
| `loadFromHtml($html)` | Load from string / Загрузить из строки |
| `include($path, $override)` | Merge blocks from another template / Объединить блоки из другого шаблона |

## Configuration / Настройка

| Method | Description |
|---|---|
| `setBlockTables($bool)` | Each block = independent table with own widths / Каждый блок = отдельная таблица |
| `setPageSize($lines)` | Rows per page. 0 = no pagination / Строк на странице. 0 = без пагинации |
| `onStartPage($block)` | Repeat block on each new page / Повторять блок на каждой новой странице |
| `onSub($parent, $subHdr, $subData, $fn)` | Register master-detail / Зарегистрировать master-detail |
| `hasBlock($name)` | Check if block exists / Проверить наличие блока |
| `getBlockNames()` | List all blocks / Список всех блоков |
| `getConfig($key)` | Read from {config} block / Прочитать из блока {config} |

## Rendering / Рендеринг

| Method | Description |
|---|---|
| `startDocument()` | Opening HTML tags / Открывающие HTML-теги |
| `endDocument()` | Closing HTML tags / Закрывающие теги |
| `renderBlock($name, $vars)` | Render block, return HTML / Отрисовать блок, вернуть HTML |
| `print($name, $vars)` | echo + auto-pagination + sub-details / вывод + авто-пагинация |
| `newPage()` | Force page break / Принудительный разрыв страницы |

## Accumulators / Аккумуляторы

| Method | Description |
|---|---|
| `getAcc($field, $N)` | Read accumulator value / Прочитать значение аккумулятора |
| `popAcc($field, $N)` | Read and reset / Прочитать и сбросить |
| `resetAcc($field, $N)` | Reset to zero / Сбросить в ноль |
| `getAllAccumulators()` | All accumulators as array / Все аккумуляторы |

## Group breaks / Группировка

| Method | Description |
|---|---|
| `checkBreak($N, $value)` | Returns true when value changes / Возвращает true при смене значения |
| `resetBreak($N)` | Reset break state / Сбросить состояние группировки |

## State properties / Свойства состояния

| Property | Description |
|---|---|
| `$rowNumber` | Current row number (set by you) / Номер строки (устанавливаете вы) |
| `$pageNumber` | Current page (read-only) / Текущая страница |
| `$linesLeft` | Lines remaining on page / Строк до конца страницы |
| `$lineNumber` | Total lines rendered / Всего выведено строк |

---

# Chapter 9. Editor1 (Simple) / Глава 9. Простой редактор

Editor1 is a simpler version of Editor2. It uses a single table for all blocks. Block names go in column A (the marker column), just like in Editor2.

Editor1 — это упрощённая версия Editor2. Все блоки в одной таблице. Имена блоков в колонке A (маркер), как и в Editor2.

**When to use Editor1:** Simple reports where all blocks have the same column widths.

**Когда использовать Editor1:** Простые отчёты, где у всех блоков одинаковая ширина колонок.

**When to use Editor2:** Complex reports with different column layouts per block (invoices, multi-section reports).

**Когда использовать Editor2:** Сложные отчёты с разной разметкой колонок по блокам (счета, многосекционные отчёты).

**URL:** `http://localhost:8000/editor/index.html`

---

# Chapter 10. Testing / Глава 10. Тестирование

ReportEngine has a test suite with 51 tests covering template compilation, accumulators, pagination, and group breaks.

ReportEngine имеет набор из 51 теста, покрывающего компиляцию шаблонов, аккумуляторы, пагинацию и группировку.

```bash
cd ReportEngine
composer install
./vendor/bin/phpunit
```

---

# Appendix A. File Structure / Приложение А. Структура файлов

```
PForm2/
├── ReportEngine/
│   ├── src/
│   │   ├── ReportEngine.php        — main engine / основной движок
│   │   ├── TemplateCompiler.php    — template parser / парсер шаблонов
│   │   └── TextTemplateParser.php  — plain text engine / движок текстовых отчётов
│   └── tests/                      — PHPUnit tests / тесты
│
├── editor2/                        — visual multi-grid editor / визуальный редактор
│   ├── index.html                  — editor application / приложение редактора
│   ├── save.php                    — save template / сохранение
│   ├── load.php                    — load template / загрузка
│   └── browse.php                  — file browser / обзор файлов
│
├── editor/                         — simple single-table editor / простой редактор
│   ├── index.html
│   └── save.php
│
└── examples/                       — usage examples / примеры
    ├── company_invoice.html        — template example / пример шаблона
    ├── report.php                  — PHP render example / пример рендеринга
    └── template.html               — basic template / базовый шаблон
```

---

# Appendix B. Quick Reference Card / Приложение Б. Краткая справочная карта

## Template syntax / Синтаксис шаблонов

```
{blockname}            — start block / начало блока
{/}                    — end block / конец блока
{$field}               — data field / поле данных
{$field:f2}            — 2 decimal places / 2 знака
{$field:z}             — suppress zeros / скрыть нули
{$field:s}             — suppress repeats / скрыть повторы
{$field:nowrap}        — never break mid-word / не переносить посимвольно
{$field:SUM(N),f2}     — accumulate into levels 1..N / накопить
{$SUM($field,N):f2}    — output accumulated total / вывести итог
{$__rownum__}          — row number / номер строки
{$__rownum__,N}        — reserve width for N digits / резерв под N цифр
{$__page__}            — page number / номер страницы
```

## PHP calls / Вызовы PHP

```php
$gen = new ReportEngine();
$gen->read('template.html');
$gen->setBlockTables(true);
$gen->setPageSize(40);
$gen->onStartPage('colheads');

echo $gen->startDocument();
echo $gen->renderBlock('header', $vars);
echo $gen->renderBlock('colheads', []);
foreach ($data as $row) {
    $gen->rowNumber++;
    $gen->print('data', $row);
}
echo $gen->renderBlock('endReport', []);
echo $gen->endDocument();
```

## Editor2 shortcuts / Горячие клавиши Editor2

```
Ctrl+B/I          — bold/italic
Ctrl+Z/Y          — undo/redo
Enter/F2          — edit cell
Escape            — cancel
Shift+Enter       — insert row
Alt+Delete        — delete row
Alt+Shift+Up/Down — move row
Alt+Up/Down       — move block
Tab/Shift+Tab     — next/prev cell
```

---

**PForm2** — HTML template engine for business reports.

**License:** Free for any use.
