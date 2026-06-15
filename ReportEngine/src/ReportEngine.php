<?php

declare(strict_types=1);

/**
 * ReportEngine — движок отчётов с внешним управлением.
 *
 * Философия (из оригинального PFORM, 1992):
 *   Движок отслеживает состояние страницы — вы решаете что печатать.
 *
 * Быстрый старт:
 *   $gen = (new ReportEngine)->read('template.html')->setPageSize(40);
 *
 *   echo $gen->startDocument();
 *   echo $gen->renderBlock('title', ['date' => date('d.m.Y')]);
 *   echo $gen->renderBlock('colhdr', []);
 *
 *   foreach ($rows as $row) {
 *       $gen->rowNumber++;
 *       echo $gen->renderBlock('item', $row);
 *       // item накапливает: {$qty:SUM(2),f2,z} → qty[1], qty[2]
 *       //                  {$amount:SUM(2),f2,z} → amount[1], amount[2]
 *
 *       if ($gen->pageEnd) {
 *           echo $gen->renderBlock('pgfooter', []);  // {$SUM($qty,1)} {$SUM($amount,1)} — вывод и сброс
 *           $gen->newPage();
 *           echo $gen->renderBlock('pgheader', []);
 *       }
 *   }
 *
 *   echo $gen->renderBlock('total', []);  // {$SUM($qty,2)} {$SUM($amount,2)} — вывод остатков и сброс
 *   echo $gen->endDocument();
 *
 * Блоки — любые имена (в шаблоне col A = {blockname}).
 * Состояние читается после каждого renderBlock():
 *   $gen->pageEnd    — страница заполнена → напечатать подвал, вызвать newPage()
 *   $gen->pageStart  — новая страница открыта → напечатать шапку
 *   $gen->linesLeft  — строк осталось на странице
 *   $gen->pageNumber — номер страницы
 *   $gen->lineNumber — всего строк напечатано в документе
 *   $gen->rowNumber  — счётчик строк (управляется вручную: $gen->rowNumber++)
 */
class ReportEngine
{
    // =========================================================================
    // Публичное состояние — читать после каждого renderBlock()
    // Аналоги переменных из оригинального PFORM (Clipper, 1992)
    // =========================================================================

    /** Номер строки в документе. Управляется вручную: $gen->rowNumber++ */
    public int  $rowNumber  = 0;          // _p_tek_str в PFORM

    /** Номер страницы. Инкрементируется в newPage(). */
    public int  $pageNumber = 1;          // p_page

    /** Строк осталось на странице (0 = без пагинации). */
    public int  $linesLeft  = 0;          // p_dstr - p_strl

    /** Страница заполнена. Проверяйте после каждого renderBlock(). */
    public bool $pageEnd    = false;      // _p_pr_endl

    /** Новая страница открыта (после newPage). Сбрасывается при первом renderBlock. */
    public bool $pageStart  = false;      // _p_pr_topl

    /** Всего строк напечатано в документе. */
    public int  $lineNumber = 0;          // p_strf

    // =========================================================================
    // Конфигурация
    // =========================================================================

    private int  $pageSize        = 0;
    private bool $pageSizeFromCode = false;

    // =========================================================================
    // Шаблон
    // =========================================================================

    private string $templateType  = 'html';
    private string $htmlShell     = '';
    private string $htmlClose     = '';
    private string $baseHtmlShell = '';

    private array $blocks    = [];   // name → raw html
    private array $compiled  = [];   // name → chunks
    private array $blockRows = [];   // name → кол-во <tr> (высота блока)
    private array $config    = [];

    // =========================================================================
    // Runtime
    // =========================================================================

    private array  $accumulators = [];   // [field => [int => float]] — аккумуляторы полей
    private array  $prevValues   = [];   // для флага s (подавление повторов)
    private array  $breakValues  = [];   // для checkBreak() — [int => mixed]
    private string $renderDate   = '';
    private string $renderTime   = '';

    /** @var ?object TextTemplateParser для .txt шаблонов */
    private ?object $parser = null;

    // =========================================================================
    // Загрузка шаблона
    // =========================================================================

    /** Загрузить шаблон из файла (.html или .txt). */
    public function read(string $path): static
    {
        if (!is_readable($path)) {
            throw new \RuntimeException("Шаблон недоступен: {$path}");
        }
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        if ($ext === 'txt') {
            $this->templateType = 'text';
            require_once __DIR__ . '/TextTemplateParser.php';
            $this->parser = new TextTemplateParser($path);
        } else {
            $this->templateType = 'html';
            $this->parseTemplate((string)file_get_contents($path));
        }
        $this->updateLinesLeft();
        return $this;
    }

    /** Загрузить HTML-шаблон из строки. */
    public function loadFromHtml(string $html): static
    {
        $this->templateType = 'html';
        $this->parseTemplate($html);
        $this->updateLinesLeft();
        return $this;
    }

    /** Догрузить блоки из второго HTML-файла (составные отчёты). */
    public function include(string $path, bool $override = false): static
    {
        if (!is_readable($path)) {
            throw new \RuntimeException("Шаблон недоступен: {$path}");
        }
        [$blocks, $compiled, $blockRows] = $this->extractBlocks((string)file_get_contents($path));
        foreach ($blocks as $name => $tpl) {
            if ($override || !isset($this->blocks[$name])) {
                $this->blocks[$name]    = $tpl;
                $this->compiled[$name]  = $compiled[$name];
                $this->blockRows[$name] = $blockRows[$name];
            }
        }
        return $this;
    }

    /** Задать размер страницы в строках (0 = без пагинации). */
    public function setPageSize(int $lines): static
    {
        $this->pageSize         = max(0, $lines);
        $this->pageSizeFromCode = true;
        $this->updateLinesLeft();
        return $this;
    }

    /** Проверить наличие блока в шаблоне. */
    public function hasBlock(string $name): bool
    {
        return isset($this->blocks[strtolower($name)]);
    }

    /** Получить значение из config-блока шаблона. */
    public function getConfig(string $key, mixed $default = null): mixed
    {
        return $this->config[strtolower($key)] ?? $default;
    }

    // =========================================================================
    // Документ
    // =========================================================================

    public function startDocument(): string
    {
        return $this->templateType === 'text' ? '' : $this->htmlShell;
    }

    public function endDocument(): string
    {
        return $this->templateType === 'text' ? '' : $this->htmlClose;
    }

    // =========================================================================
    // Рендер — основной метод
    // =========================================================================

    /**
     * Рендерит блок и возвращает HTML.
     *
     * Обновляет после вызова:
     *   $this->pageEnd    — если страница заполнена (аналог _p_pr_endl в PFORM)
     *   $this->pageStart  — сбрасывается в false (аналог _p_pr_topl)
     *   $this->linesLeft  — уменьшается на высоту блока
     *   $this->lineNumber — инкрементируется на высоту блока
     *
     * Аккумуляторы: плейсхолдеры {$field:SUM(N)} накапливают автоматически.
     * {$SUM(N)} в шаблоне выводит аккумулятор N и обнуляет его.
     *
     * Если блок не найден — возвращает '' (тихо, без исключения).
     */
    public function renderBlock(string $name, array $vars = []): string
    {
        if ($this->templateType === 'text' && $this->parser !== null) {
            $vars['__date__']   = date('d.m.Y');
            $vars['__time__']   = date('H:i:s');
            $vars['__page__']   = $this->pageNumber;
            $vars['__rownum__'] = $this->rowNumber;
            return $this->parser->renderBlock($name, $vars);
        }

        $html = $this->doRender($name, $vars);
        if ($html === null) {
            return '';
        }

        $this->pageStart = false;

        $height = $this->blockRows[strtolower($name)] ?? 1;
        $this->lineNumber += $height;

        if ($this->pageSize > 0) {
            $this->linesLeft -= $height;
            $this->pageEnd    = $this->linesLeft <= 0;
        }

        return $this->wrapBlock($name, $html);
    }

    /**
     * Перейти на новую страницу.
     * Аналог перехода страницы в PFORM: pageNumber++, linesLeft = pageSize,
     * _p_pr_topl = 1 (pageStart = true).
     *
     * Вызывать после рендера подвала страницы, перед рендером шапки следующей.
     */
    public function newPage(): void
    {
        $this->pageNumber++;
        $this->linesLeft  = $this->pageSize;
        $this->pageEnd    = false;
        $this->pageStart  = true;     // аналог _p_pr_topl
        $this->prevValues = [];       // сбросить подавление повторов
    }

    // =========================================================================
    // Аккумуляторы — привязаны к полям, аналог P_SUMP в PFORM
    // Структура: $accumulators[field][level] = float
    // =========================================================================

    /** Прочитать аккумулятор уровня N поля (не сбрасывает). */
    public function getAcc(string $field, int $n): float
    {
        return $this->accumulators[$field][$n] ?? 0.0;
    }

    /** Прочитать и сбросить аккумулятор уровня N поля. */
    public function popAcc(string $field, int $n): float
    {
        $val = $this->accumulators[$field][$n] ?? 0.0;
        unset($this->accumulators[$field][$n]);
        return $val;
    }

    /** Сбросить аккумулятор уровня N поля (если N=0, сбросить все уровни поля). */
    public function resetAcc(string $field, int $n = 0): static
    {
        if ($n === 0) {
            $this->accumulators[$field] = [];
        } else {
            unset($this->accumulators[$field][$n]);
        }
        return $this;
    }

    /** Все аккумуляторы [field => [level => value]]. */
    public function getAllAccumulators(): array
    {
        return $this->accumulators;
    }

    // =========================================================================
    // Прерывание — аналог P_BREAK в PFORM
    // =========================================================================

    /**
     * Проверить смену группы. Аналог P_BREAK в оригинальном PFORM.
     *
     * Хранит предыдущее значение по ID прерывания.
     * При первом вызове с данным ID — запоминает значение, возвращает false.
     * При следующем вызове — возвращает true если значение изменилось.
     *
     * Пример:
     *   foreach ($rows as $row) {
     *       if ($gen->checkBreak(1, $row['company'])) {
     *           echo $gen->renderBlock('grpfooter', ['sum' => $gen->getAcc(1)]);
     *           $gen->resetAcc(1);
     *       }
     *       $gen->rowNumber++;
     *       echo $gen->renderBlock('item', $row);
     *   }
     *   echo $gen->renderBlock('grpfooter', ['sum' => $gen->getAcc(1)]);
     */
    public function checkBreak(int $n, mixed $value): bool
    {
        if (!array_key_exists($n, $this->breakValues)) {
            // Первый вызов — инициализация, не прерывание
            $this->breakValues[$n] = $value;
            return false;
        }
        if ($this->breakValues[$n] !== $value) {
            $this->breakValues[$n] = $value;
            return true;
        }
        return false;
    }

    /** Сбросить состояние checkBreak для ID N (или всех если N = 0). */
    public function resetBreak(int $n = 0): void
    {
        if ($n === 0) {
            $this->breakValues = [];
        } else {
            unset($this->breakValues[$n]);
        }
    }

    // =========================================================================
    // Внутренний рендер
    // =========================================================================

    private function doRender(string $name, array $vars): ?string
    {
        $key = strtolower($name);
        if (!isset($this->compiled[$key])) {
            return null;
        }

        if ($this->renderDate === '') {
            $this->renderDate = date('d.m.Y');
            $this->renderTime = date('H:i');
        }
        $vars = array_merge([
            '__page__'   => (string)$this->pageNumber,
            '__rownum__' => (string)$this->rowNumber,
            '__date__'   => $this->renderDate,
            '__time__'   => $this->renderTime,
        ], $vars);

        $out = [];
        foreach ($this->compiled[$key] as $chunk) {
            if (is_string($chunk)) {
                $out[] = $chunk;
                continue;
            }

            // {$SUM($field,N)} — вывести аккумулятор N поля field и обнулить его
            if ($chunk['sum_of_field'] !== null) {
                $field = $chunk['sum_of_field'];
                $level = $chunk['sum_of_level'];
                $val = $this->accumulators[$field][$level] ?? 0.0;
                unset($this->accumulators[$field][$level]);   // автоматический сброс при выводе
                $out[] = $this->formatValue((string)$val, $chunk);
                continue;
            }

            // Обычный плейсхолдер
            $fieldName = $chunk['name'];
            $raw = (string)($vars[$fieldName]
                ?? $vars[strtolower($fieldName)]
                ?? $vars[strtoupper($fieldName)]
                ?? '');

            // Флаг s — подавление повторяющихся значений
            if ($chunk['s']) {
                if (isset($this->prevValues[$fieldName]) && $this->prevValues[$fieldName] === $raw) {
                    $out[] = '—';
                    continue;
                }
                $this->prevValues[$fieldName] = $raw;
            }

            // Накопление в аккумуляторы (SUM(N))
            // SUM(N) означает: копить в уровни 1..N поля
            foreach ($chunk['acc'] as $n) {
                $num = TemplateCompiler::normalizeNumericValue($raw);
                if (!isset($this->accumulators[$fieldName])) {
                    $this->accumulators[$fieldName] = [];
                }
                $this->accumulators[$fieldName][$n] = ($this->accumulators[$fieldName][$n] ?? 0.0) + $num;
            }

            $out[] = $this->formatValue($raw, $chunk);
        }

        return implode('', $out);
    }

    private function formatValue(string $raw, array $chunk): string
    {
        // Флаг z — подавление нулей
        if ($chunk['z'] && TemplateCompiler::isZero($raw)) {
            return '';
        }

        switch ($chunk['fmt']) {
            case 'f':
                return number_format(
                    TemplateCompiler::normalizeNumericValue($raw),
                    $chunk['precision'], ',', ' '
                );
            case 'date':
                return preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $raw, $mm)
                    ? "{$mm[3]}.{$mm[2]}.{$mm[1]}" : $raw;
            case 'datetime':
                return preg_match('/^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}:\d{2})/', $raw, $mm)
                    ? "{$mm[3]}.{$mm[2]}.{$mm[1]} {$mm[4]}" : $raw;
            case 'upper':
                return mb_strtoupper($raw, 'UTF-8');
            case 'lower':
                return mb_strtolower($raw, 'UTF-8');
        }

        if ($chunk['maxlen'] > 0) {
            $len = mb_strlen($raw, 'UTF-8');
            if ($len > $chunk['maxlen']) {
                return mb_substr($raw, 0, $chunk['maxlen'], 'UTF-8') . '…';
            }
        }

        return $raw;
    }

    private function wrapBlock(string $name, string $html): string
    {
        $cls = 'blk-' . strtolower(preg_replace('/[^a-z0-9]+/i', '-', $name));
        return "<tbody class=\"{$cls}\">\n{$html}</tbody>\n";
    }

    // =========================================================================
    // Парсинг шаблона
    // =========================================================================

    private function parseTemplate(string $html): void
    {
        $firstTr = stripos($html, '<tr');
        $this->baseHtmlShell = $firstTr !== false ? substr($html, 0, $firstTr) : '';
        $closePos = strrpos($html, '</table>');
        $this->htmlClose = $closePos !== false
            ? substr($html, $closePos)
            : "</table>\n</body>\n</html>\n";

        [$this->blocks, $this->compiled, $this->blockRows] = $this->extractBlocks($html);
        $this->rebuildHtmlShell();
    }

    private function extractBlocks(string $html): array
    {
        [$blocks, $compiled, $blockRows] = TemplateCompiler::parseHtmlBlocks($html);
        if (isset($blocks['config'])) {
            $this->applyConfig($blocks['config']);
            unset($blocks['config'], $compiled['config'], $blockRows['config']);
        }
        return [$blocks, $compiled, $blockRows];
    }

    private function applyConfig(string $configHtml): void
    {
        preg_match_all('/<t[dh]\b[^>]*>(.*?)<\/t[dh]>/si', $configHtml, $cells);
        $cfg = [];
        foreach ($cells[1] as $cell) {
            $text = trim(strip_tags(str_replace(['&nbsp;', "\u{00A0}"], ' ', $cell)));
            if (preg_match('/^(\w+)\s*=\s*(.+)$/', $text, $kv)) {
                $cfg[strtolower($kv[1])] = trim($kv[2]);
            }
        }
        $this->config = $cfg;
        if (!$this->pageSizeFromCode && isset($cfg['pagesize'])) {
            $this->pageSize = max(0, (int)$cfg['pagesize']);
        }
    }

    private function rebuildHtmlShell(): void
    {
        $css = "@media print {\n\t@page { margin: 0; }\n\ttbody { page-break-inside: avoid; }\n}";
        $shell = $this->baseHtmlShell;
        $tag   = "<style>\n\t\t{$css}\n\t\t</style>";
        if (($pos = stripos($shell, '</head>')) !== false) {
            $shell = substr($shell, 0, $pos) . "\t{$tag}\n" . substr($shell, $pos);
        } elseif (($pos = stripos($shell, '<body')) !== false) {
            $shell = substr($shell, 0, $pos) . "{$tag}\n" . substr($shell, $pos);
        }
        $this->htmlShell = $shell;
    }

    private function updateLinesLeft(): void
    {
        $this->linesLeft = $this->pageSize > 0 ? $this->pageSize : 0;
        $this->pageEnd   = false;
    }
}
