# PForm2 — Report Engine Reference

A PHP block-printing engine driven by plain HTML templates. Part of the Olevsoft toolset.

## The idea

> **The template holds the look; your program holds the logic.**

A PForm2 template is a library of *blocks* — named pieces of an HTML table with `{$field}` placeholders. Your program decides which block to print, when, how many times and with which data. The engine fills the fields, keeps running totals and cuts the output into pages.

This differs from a classic report designer (FastReport, Crystal Reports), where the template describes a fixed structure — header, data band, footer — and the tool walks the data itself. PForm2 has no such structure and no built-in loop over data: a document is whatever sequence of `print` calls your code makes. A document can therefore be as complex as you need — conditions, loops, nested documents are ordinary PHP, not features of a template language. For the same reason templates contain no `IF`/`ELSE`, calculated fields or user functions: that logic belongs in the calling code.

## How it works

A template is an ordinary HTML page — a grid of cells, styled with normal CSS. One invisible column (column A, never printed) is the **marker column**: it holds the names of the blocks. Each block is its own table, so blocks may have different column counts and widths.

```
{data}
        {$item_name}        {$price:f2}
{/}
```

```php
$gen->read('invoice.html');
echo $gen->renderBlock('header', $head);
foreach ($items as $row) $gen->print('data', $row);
echo $gen->renderBlock('endReport', []);
```

## Blocks

A block is a named group of rows that prints only when your code asks for it — once, for every record, several times, or never. Think of blocks as stamps: the template is the set of stamps, the script decides where and how often to press each one.

**Block names are entirely yours.** The engine attaches no meaning to any name. These are only habits that make templates readable:

| Name | Usually used for |
|---|---|
| `header` | top of the document |
| `colheads` | column captions |
| `data` | one record |
| `serial` / `subdata` | rows belonging to a record (sub-detail) |
| `groupheader` / `groupfooter` | start / end of a group |
| `endReport`, `pagefooter` | totals, page bottom |

Names matter only where you pass them to the engine yourself: `print('data', …)`, `onStartPage('colheads')`, `onSub('data', …)`.

## Field syntax

A placeholder is `{$name}`, with optional colon-separated flags, e.g. `{$total:SUM(1),f2}`.

| Flag | Meaning |
|---|---|
| `f2` | fixed to 2 decimal places |
| `z` | suppress zero values |
| `s` | suppress repeats |
| `nowrap` | no text wrapping |
| `upper` | force uppercase |
| `date` | format as a date |
| `raw` | insert as HTML, without escaping (see below) |

System fields such as `{$__rownum__}` give the current row number.

## HTML escaping

Field values are **HTML-escaped by default**: a value such as `<b>x</b>` or `A & B` is printed as text, so data from a database (a customer name, a comment) can never inject markup or script into a document. When a value is trusted HTML on purpose — an `<img>` logo, a ready-made `<span>` — mark the field in the template: `{$logo:raw}`. Use `raw` only for HTML your own program builds, never for text that came from users.

## Accumulators

Any numeric field can accumulate a running total with `SUM(N)`, where N is the accumulator level; levels give several independent totals (per group, per document, grand total). Output the total anywhere with `{$SUM($field,N):f2}`. Together with group breaks this produces subtotals and a grand total with no PHP arithmetic.

## Pagination

`setPageSize` sets the page size; the engine starts new pages automatically as you print. `onStartPage('colheads')` prints the named block at the top of every page, `newPage()` forces a break.

## Master-detail and group breaks

For a record with sub-records (an order and its lines, a product and its locations) register `onSub`: the callback returns the detail rows and the engine prints them after each master row. `checkBreak` tells your code when a grouping field has changed, so you print the group footer and the next group header yourself — in the order you want.

## Editor2

Blocks are designed visually in Editor2 (a spreadsheet-like editor): add and name blocks, type labels and `{$field}` placeholders into cells, format cells, set column widths per block, preview against sample or live data, save as plain HTML. Insert/delete rows and columns, undo/redo and keyboard navigation work as in a spreadsheet.

## Output

A filled template renders to a paginated, printable HTML page. PDF export has two engines: TCPDF (default, pure PHP) or headless Chromium for pixel-accurate complex CSS. A separate template parser outputs plain ESC-code text for dot-matrix and receipt printers, from the same data.

The same report can also be written as an Excel workbook (XLSX): `HtmlToXlsx::convert($html)` turns the finished HTML into a sheet where blocks of different widths share one column grid, numbers and dates are real numbers and dates (not text), and print-only blocks (page footers, repeated column headers) are left out. It needs only PHP's DOM and ZipArchive — no library. Set `ReportEngine::$typedCells = true` before rendering so the engine marks numbers (`:fN`, `:num`) and dates (`:date`) for the converter.

## Column alignment between blocks

Every block is its own table with its own column widths. Blocks printed together (header, data, subtotal, total) must share their column edges, otherwise a block looks shifted in print and adds extra narrow columns to the Excel export. Give every row of a block the same total width, make short/full variants separate blocks, and check a finished report with `HtmlToXlsx::diagnose($html)`, which lists the blocks that do not fit the table's grid. This applies to the one-table-per-block mode (`setBlockTables(true)`); in the default single-table mode columns are matched by number, so use `colspan`. A worked example is in `examples/alignment/`.

## Known limits

- **Excel export is converted from the finished HTML**, not built separately: a template whose blocks have very different column layouts is put on one shared grid (merged cells where needed), charts and images are not exported, and the result has been checked in LibreOffice only, not in Microsoft Excel.
- **Page orientation is set once per document**, not per block or per page.
- **No expressions inside templates** (conditions, calculated fields, user functions) — by design; do it in PHP.
- **Page capacity is estimated, not measured.** The engine estimates how many rows fit a page from the page height and row heights, so very tall or wrapping rows can break a page earlier or later than expected, and TCPDF and Chromium may paginate slightly differently.
- **Templates are not validated before use.** An unknown flag or a misspelt block name is ignored rather than reported.
