<?php

declare(strict_types=1);

require_once __DIR__ . '/TemplateCompiler.php';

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
    private bool $blockTables     = false;

    // =========================================================================
    // Шаблон
    // =========================================================================

    private string $templateType  = 'html';
    private string $htmlShell     = '';
    private string $htmlClose     = '';
    private string $baseHtmlShell = '';

    private array $blocks    = [];   // name → raw html
    private array $compiled  = [];   // name → chunks
    private array $blockRows   = [];   // name → кол-во <tr> (высота блока)
    private array $blockStyles = [];   // name → table style string
    private array $config      = [];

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

    // onStartPage / onSub
    private ?string $startPageBlock = null;   // блок для авто-повтора заголовка на каждой странице
    private array   $subHandlers    = [];     // [parentBlock => [subHdr, subData, callback]]

    // PDF-режим: движок сам накапливает HTML, вызывающему коду не нужно
    // ничего менять (ни ob_start(), ни другой порядок вызовов) — см. toPdf().
    private string $pdfBuffer = '';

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

    /** Каждый блок — отдельная таблица (независимые ширины колонок). */
    public function setBlockTables(bool $enable = true): static
    {
        $this->blockTables = $enable;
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
        if ($this->templateType === 'text') return '';

        // Новый документ — сбрасываем буфер PDF-режима (защита от повторного
        // startDocument() без промежуточного endDocument())
        if ($this->pdfConfig['enabled']) $this->pdfBuffer = '';

        if ($this->blockTables) {
            // Убираем <table> из shell — каждый блок создаёт свою
            $shell = $this->htmlShell;
            $shell = preg_replace('/<table\b[^>]*>\s*$/is', '', $shell);
            // Гарантированный отступ между колонками и перенос длинного текста —
            // на уровне движка, а не на совести каждого шаблона (52 из ~66
            // отчётов используют blockTables=true; раньше padding нигде не
            // задавался по умолчанию — соседние ячейки без border визуально
            // сливались, если значение почти заполняло свою колонку).
            // .pf2-blk — общий класс, добавляется в wrapBlock() к каждой
            // блок-таблице; конкретный td со своим inline style (align,
            // border и т.д.) не задаёт padding — эти правила его не перебивают.
            //
            // word-break:break-all вместо/вместе с overflow-wrap:break-word —
            // строка без пробелов/дефисов (напр. "SMBT3904E6327", 13 символов
            // подряд) НЕ переносится одним только overflow-wrap в некоторых
            // браузерах/PDF-движках: он режет только там, где сам решит, что
            // "можно" (после дефиса/слэша), а сплошной алфанумерик оставляет
            // как есть — тот вылезает за границу ячейки и визуально сдвигает
            // всё справа. break-all режет по любому символу без исключений —
            // гарантия, что ширина колонки не превышается никогда.
            // overflow:hidden — страховка на случай, если перенос всё же не
            // сработает (экзотический движок PDF-рендера и т.п.): обрезает,
            // а не даёт содержимому "вылезти" и сдвинуть соседние колонки.
            //
            // padding уменьшен с 6px до 3px по горизонтали (2026-07): 6px с
            // каждой стороны (12px итого) съедали слишком много места у узких
            // числовых колонок (напр. "#" шириной 20px, оставалось 8px —
            // двузначный номер строки переносился посимвольно "1"/"0", что
            // выглядит гораздо хуже слитого текста). 3px по-прежнему даёт
            // ясно видимый зазор (проверено рендером — не 0), но не съедает
            // ширину настолько агрессивно.
            $style = '<style>.pf2-blk td{padding:2px 3px;word-wrap:break-word;overflow-wrap:break-word;word-break:break-all;overflow:hidden;box-sizing:border-box;}</style>';
            return $this->emit($style . $shell);
        }
        return $this->emit($this->htmlShell);
    }

    /**
     * Закрывает документ. В обычном режиме — просто возвращает закрывающий HTML
     * (как раньше). Если включён toPdf() — здесь же конвертирует ВЕСЬ накопленный
     * документ (shell + все renderBlock()/print() с момента startDocument()) в PDF
     * и возвращает готовый PDF (или отдаёт напрямую в браузер при dest=I/D/F).
     *
     * Вызывающему коду НЕ нужно ничего менять между HTML- и PDF-выводом:
     *   echo $gen->startDocument();
     *   ...цикл с print()/renderBlock()...
     *   echo $gen->endDocument();
     * работает одинаково в обоих режимах — при PDF все промежуточные echo молча
     * печатают '' (реальный HTML уходит в внутренний буфер, а не в вывод), а
     * endDocument() в конце возвращает уже готовый PDF.
     */
    public function endDocument(): string
    {
        if ($this->templateType === 'text') return '';

        if ($this->blockTables) {
            // Убираем </table> из close
            $close = $this->htmlClose;
            $close = preg_replace('/^\s*<\/table>/i', '', $close);
        } else {
            $close = $this->htmlClose;
        }

        if (!$this->pdfConfig['enabled']) {
            return $close;
        }

        // PDF-режим: emit() дописал $close в pdfBuffer — теперь в буфере лежит
        // полный документ целиком, конвертируем его разом.
        $this->emit($close);
        return $this->renderPdf($this->pdfBuffer) ?? '';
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
            return $this->emit($this->parser->renderBlock($name, $vars));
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

        return $this->emit($this->wrapBlock($name, $html));
    }

    /**
     * Единая точка вывода для startDocument()/renderBlock()/endDocument().
     *
     * Вне PDF-режима — прозрачный проход (возвращает $html как есть, поведение
     * не меняется). В PDF-режиме — перехватывает контент во внутренний буфер и
     * возвращает '' вместо него: существующий код (echo $gen->renderBlock(...))
     * продолжает работать без изменений, просто ничего не печатает — весь HTML
     * копится в $this->pdfBuffer до endDocument(), который отдаёт его в TCPDF.
     *
     * Без этого узла caller был бы обязан знать про ob_start() вокруг всей
     * последовательности вызовов (как того требовала старая реализация) —
     * либо получал бы вперемешку HTML-фрагменты и PDF-байты в одном ответе.
     */
    private function emit(string $html): string
    {
        if ($this->pdfConfig['enabled']) {
            $this->pdfBuffer .= $html;
            return '';
        }
        return $html;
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

    /**
     * Сбросить подавление повторов (флаг :s) для поля $field, или для всех
     * полей сразу, если $field не указан.
     *
     * Раньше подавление сбрасывалось только автоматически в newPage() — это
     * означало, что группировка "не повторять значение" была жёстко привязана
     * к границе страницы. На практике границы групп (новый чек, новый клиент,
     * новый документ и т.п.) почти никогда не совпадают со страницей — нужен
     * способ сбросить подавление ИМЕННО на границе группы, управляемый снаружи.
     *
     * Использование — перед первой строкой новой группы (тот же момент, что
     * и checkBreak()/resetAcc()):
     *   foreach ($receipts as $rc) {
     *       $gen->resetDup();               // на первой строке чека поля не гасятся
     *       foreach ($rc['rows'] as $row) {
     *           echo $gen->renderBlock('item', [
     *               'receipt_no' => $rc['id'], ...  // :s теперь можно оставить в шаблоне
     *           ]);
     *       }
     *   }
     *
     * newPage() по-прежнему сбрасывает подавление автоматически (постранично) —
     * resetDup() дополняет это, а не заменяет: пагинация и группы — разные
     * границы, обе должны уметь сбрасывать состояние независимо.
     */
    public function resetDup(?string $field = null): void
    {
        if ($field === null) {
            $this->prevValues = [];
        } else {
            unset($this->prevValues[$field]);
        }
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
    // Вспомогательные публичные методы
    // =========================================================================

    /**
     * Вернуть список имён всех блоков шаблона.
     * Используется для условного рендера: if (in_array('colheads', $gen->getBlockNames())).
     */
    public function getBlockNames(): array
    {
        return array_keys($this->compiled);
    }

    /**
     * Вывести блок напрямую в stdout (алиас echo renderBlock).
     * Удобен для отчётов: $gen->print('data', $row) вместо echo $gen->renderBlock('data', $row).
     * Если зарегистрирован onSub для этого блока — автоматически выводит sub-блоки.
     */
    public function print(string $name, array $vars = []): void
    {
        // Авто-повтор заголовка после newPage() (onStartPage)
        if ($this->pageStart && $this->startPageBlock !== null) {
            $lowerName = strtolower($name);
            // Не повторяем сам блок заголовка рекурсивно
            if ($lowerName !== $this->startPageBlock) {
                echo $this->renderBlock($this->startPageBlock, []);
            }
        }

        echo $this->renderBlock($name, $vars);

        $key = strtolower($name);
        if (!isset($this->subHandlers[$key])) {
            return;
        }

        // Несколько sub-handler'ов на один parent (serial, location и т.д.)
        foreach ($this->subHandlers[$key] as [$subHdr, $subData, $callback]) {
            $subRows = $callback($vars);
            if (empty($subRows)) continue;

            $hdrPrinted = false;
            foreach ($subRows as $subRow) {
                if (!$hdrPrinted && $subHdr !== '' && $this->hasBlock($subHdr)) {
                    echo $this->renderBlock($subHdr, $vars);
                    $hdrPrinted = true;
                }
                echo $this->renderBlock($subData, $subRow);
            }
        }
    }

    /**
     * Зарегистрировать блок заголовка для авто-повтора на каждой новой странице.
     * После вызова newPage() при первом print()/renderBlock() заголовок выводится автоматически.
     *
     * Пример:
     *   if (in_array('colheads', $gen->getBlockNames())) $gen->onStartPage('colheads');
     */
    public function onStartPage(string $block): static
    {
        $this->startPageBlock = strtolower($block);
        return $this;
    }

    /**
     * Зарегистрировать master-detail обработчик.
     * После каждого print($parentBlock) автоматически:
     *   1. Вызывает $callback($vars) → получает массив строк
     *   2. Печатает $subHdrBlock один раз (если блок существует и строки не пусты)
     *   3. Печатает $subDataBlock для каждой строки
     *
     * Пример (серийные номера):
     *   $gen->onSub('data', 'subcolheads', 'subdata', function($row) use ($snStmt) {
     *       $snStmt->execute([$row['nm_zp']]);
     *       return $snStmt->fetchAll(PDO::FETCH_ASSOC);
     *   });
     */
    public function onSub(string $parent, string $subHdr, string $subData, callable $callback): static
    {
        $this->subHandlers[strtolower($parent)][] = [$subHdr, $subData, $callback];
        return $this;
    }

    // =========================================================================
    // PDF — вывод в PDF через TCPDF
    // =========================================================================

    /** @var array Конфигурация PDF */
    private array $pdfConfig = [
        'enabled'       => false,
        'engine'        => 'tcpdf',   // 'tcpdf' (библиотека) | 'chromium' (без PHP-зависимостей)
        'format'        => 'A4',
        'orientation'   => 'P',       // P=portrait, L=landscape
        'margins'       => [15, 15, 15],   // [top, right, left] в мм
        'font'          => 'dejavusans',
        'fontsize'      => 10,
        'author'        => 'PForm2',
        'title'         => 'Report',
        'subject'       => '',
        'header_html'   => '',
        'footer_html'   => '',
        'dest'          => 'I',       // I=inline, D=download, F=file, S=string
        'filepath'      => '',
        'chromium_path' => '',        // явный путь к бинарнику (иначе автопоиск)
        'tmp_dir'       => '',        // каталог для временных файлов chromium-движка
                                       // (по умолч. sys_get_temp_dir(); snap-версии
                                       // Chromium иногда не видят системный /tmp —
                                       // тогда указать доступный каталог, напр. $HOME)
    ];

    /**
     * Включить PDF-вывод.
     *
     * После вызова toPdf() ничего в остальном коде менять не нужно — тот же
     * вызов startDocument()/renderBlock()/print()/endDocument(), что и для
     * HTML, автоматически даёт PDF: движок сам копит HTML во внутренний
     * буфер (см. emit()), а endDocument() конвертирует его в PDF и либо
     * возвращает готовые байты (dest='S'), либо сразу отдаёт в браузер
     * (dest='I'/'D'/'F').
     *
     * Два движка на выбор (cfg['engine']):
     *
     *   'tcpdf' (по умолчанию) — библиотека TCPDF. Требует Composer
     *     (`composer require tecnickcom/tcpdf`) или системный пакет
     *     (Debian/Ubuntu: `apt install php-tcpdf`). Плюс: не нужен внешний
     *     процесс. Минус: собственный HTML/CSS-парсер TCPDF слабее браузерного
     *     (игнорирует часть современного CSS).
     *
     *   'chromium' — БЕЗ единой PHP/Composer-зависимости. Отдаёт уже готовый
     *     HTML движка headless-Chromium/Chrome через --print-to-pdf — тот же
     *     механизм, что у Puppeteer/Playwright. Плюсы: полная поддержка
     *     @media print/@page, реальные системные шрифты (кириллица и любой
     *     юникод работают из коробки — в отличие от 14 встроенных PDF-шрифтов
     *     TCPDF, где кириллицы нет вообще). Требует установленный бинарник
     *     (chromium/chromium-browser/google-chrome) — ищется автоматически,
     *     путь можно задать явно через cfg['chromium_path'].
     *
     * @param array $cfg Опции:
     *   engine      — 'tcpdf' | 'chromium' (по умолч. 'tcpdf')
     *   format      — 'A4', 'A3', 'Letter', 'Legal' (по умолч. 'A4')
     *   orientation — 'P' (portrait) / 'L' (landscape)
     *   margins     — [top, right, left] в мм
     *   font        — шрифт TCPDF ('helvetica', 'dejavusans', 'freeserif') — игнорируется chromium-движком
     *   fontsize    — базовый размер шрифта (по умолч. 10) — игнорируется chromium-движком
     *   title       — заголовок PDF (метаданные)
     *   author      — автор PDF
     *   header_html — HTML для верхнего колонтитула страницы — только engine='tcpdf'
     *   footer_html — HTML для нижнего колонтитула страницы — только engine='tcpdf'
     *   dest        — 'I' (inline), 'D' (download), 'F' (file), 'S' (string)
     *   filepath    — путь для сохранения (при dest='F')
     *   chromium_path — явный путь к бинарнику Chromium/Chrome — только engine='chromium'
     *   tmp_dir       — каталог для временных файлов — только engine='chromium'
     *
     *   Также можно передать callback: function(TCPDF $pdf): void — только engine='tcpdf',
     *   для тонкой настройки PDF перед рендером.
     */
    public function toPdf(array $cfg = []): static
    {
        $this->pdfConfig = array_merge($this->pdfConfig, $cfg);
        $this->pdfConfig['enabled'] = true;
        $this->pdfBuffer = '';
        return $this;
    }

    /**
     * Преобразовать HTML-контент в PDF и вернуть/вывести его.
     *
     * Обычно вызывать напрямую не нужно — endDocument() делает это сам из
     * внутреннего буфера. Метод остаётся публичным для ручного использования
     * (например, конвертации готового HTML-отчёта, полученного не через этот
     * движок).
     *
     * @param string $html Полный HTML-документ
     * @return string|null Строка PDF (при dest='S') или null (при I/D/F выводе напрямую)
     */
    public function renderPdf(string $html): ?string
    {
        if (!$this->pdfConfig['enabled']) {
            return $html;
        }

        $cfg = $this->pdfConfig;

        if (($cfg['engine'] ?? 'tcpdf') === 'chromium') {
            return $this->renderPdfViaChromium($html, $cfg);
        }

        $this->ensureTcpdfLoaded();

        $pdf = new TCPDF(
            $cfg['orientation'],
            'mm',
            $cfg['format'],
            true,
            'UTF-8',
            false
        );

        $pdf->setCreator('PForm2');
        $pdf->setAuthor($cfg['author'] ?? 'PForm2');
        $pdf->setTitle($cfg['title'] ?? 'Report');
        $pdf->setSubject($cfg['subject'] ?? '');

        // Отключаем стандартные шапку/подвал TCPDF
        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(false);

        // Пользовательская шапка
        if (!empty($cfg['header_html'])) {
            $pdf->setHeaderData('', 0, '', '', [0,0,0], [0,0,0]);
            $pdf->setHeaderFont([$cfg['font'], '', 8]);
            $pdf->setPrintHeader(true);
        }

        // Пользовательский подвал
        if (!empty($cfg['footer_html'])) {
            $pdf->setFooterData([0,0,0], [0,0,0]);
            $pdf->setFooterFont([$cfg['font'], '', 8]);
            $pdf->setPrintFooter(true);
        }

        $margins = $cfg['margins'];
        $pdf->setMargins($margins[2] ?? 15, $margins[0] ?? 15, $margins[1] ?? 15);

        // Авто-разрыв страницы
        $pdf->setAutoPageBreak(true, ($margins[0] ?? 15) + 10);

        // Шрифт
        $pdf->SetFont($cfg['font'], '', $cfg['fontsize']);

        // Callback для кастомизации
        if (isset($cfg['callback']) && is_callable($cfg['callback'])) {
            call_user_func($cfg['callback'], $pdf);
        }

        $pdf->AddPage();

        // Пользовательский колонтитул
        if (!empty($cfg['header_html'])) {
            $pdf->writeHTMLCell(0, 0, '', '', $cfg['header_html'], 0, 1, false, true);
        }

        // Основной HTML + inline SVG заменяем на стандартные теги
        // TCPDF лучше работает с чистым HTML (убираем @page CSS)
        $html = preg_replace('/@media\s+print\s*\{[^}]*\}/is', '', $html);
        $html = preg_replace('/@page\s*\{[^}]*\}/is', '', $html);

        // TCPDF-парсер таблиц эмитит безобидные "Undefined array key thead/trids"
        // на любой <table> без <thead> (все шаблоны PForm2 — voluntarily bare
        // <table><tbody>) — это известная особенность TCPDF на PHP 8.1+, не
        // связанная с нашим шаблоном. Подавляем ТОЛЬКО эти два конкретных
        // warning'а и ТОЛЬКО вокруг этого вызова — остальные ошибки (в т.ч.
        // из нашего собственного кода) по-прежнему всплывают как обычно.
        $prevHandler = set_error_handler(static function (int $errno, string $errstr): bool {
            if ($errno === E_WARNING && str_contains($errstr, 'Undefined array key')
                && (str_contains($errstr, '"thead"') || str_contains($errstr, '"trids"'))) {
                return true; // подавлено
            }
            return false; // всё остальное — обычному обработчику
        });
        try {
            $pdf->writeHTML($html, true, false, true, false, '');
        } finally {
            set_error_handler($prevHandler);
        }

        // Пользовательский подвал
        if (!empty($cfg['footer_html'])) {
            // TCPDF сам обрабатывает footer через setFooterData
        }

        $dest = $cfg['dest'] ?? 'I';
        $file = $cfg['filepath'] ?? '';

        if ($dest === 'S') {
            return $pdf->Output($file ?: 'report.pdf', 'S');
        }

        $pdf->Output($file ?: 'report.pdf', $dest);
        return null;
    }

    /**
     * Гарантирует, что класс TCPDF доступен, независимо от способа установки:
     *   1. Уже загружен (composer require tecnickcom/tcpdf — обычный случай, ничего
     *      делать не нужно, class_exists видит его через автозагрузчик).
     *   2. Системный пакет (Debian/Ubuntu php-tcpdf и т.п.) — пробуем несколько
     *      известных путей как запасной вариант.
     *   3. Ничего не найдено — понятная ошибка вместо "Class TCPDF not found"
     *      в случайном месте середины рендера.
     *
     * Раньше здесь был жёстко прошитый require_once '/usr/share/php/tcpdf/...' —
     * работал только на Debian/Ubuntu с установленным php-tcpdf и падал везде
     * ещё, включая сборки, где TCPDF стоит через Composer.
     */
    private function ensureTcpdfLoaded(): void
    {
        // autoload=true (по умолчанию): даёт шанс composer-автозагрузчику, если
        // vendor/autoload.php уже подключён потребителем библиотеки — иначе
        // composer-путь никогда бы не сработал, только жёстко зашитые системные.
        if (class_exists('TCPDF', true)) {
            return;
        }

        foreach ([
            '/usr/share/php/tcpdf/tcpdf.php',   // Debian/Ubuntu (php-tcpdf)
            '/usr/share/tcpdf/tcpdf.php',       // некоторые RPM-сборки
        ] as $path) {
            if (is_readable($path)) {
                require_once $path;
                return;
            }
        }

        throw new \RuntimeException(
            'TCPDF не найден. PDF-экспорт (toPdf()) требует библиотеку TCPDF — ' .
            'она не входит в PForm2 как обязательная зависимость. Установите её ' .
            'через Composer (composer require tecnickcom/tcpdf) или системным пакетом ' .
            '(Debian/Ubuntu: apt install php-tcpdf).'
        );
    }

    // =========================================================================
    // PDF через headless Chromium — БЕЗ единой PHP/Composer-зависимости.
    // Тот же механизм, что использует Puppeteer/Playwright: browser сам рендерит
    // HTML+CSS (полная поддержка @media print/@page, реальные системные шрифты —
    // кириллица работает без танцев с embedding, в отличие от 14 встроенных
    // PDF-шрифтов TCPDF, где кириллицы нет вообще).
    // =========================================================================

    private function renderPdfViaChromium(string $html, array $cfg): ?string
    {
        $bin = $this->findChromiumBinary($cfg['chromium_path'] ?? '');

        // @page CSS — единый способ задать формат/поля страницы, который
        // одинаково понимают и Chromium, и (для tcpdf-пути) наши же cfg-ключи
        // format/orientation/margins остаются общим языком между движками.
        $format      = $cfg['format'] ?? 'A4';
        $orientation = (($cfg['orientation'] ?? 'P') === 'L') ? ' landscape' : '';
        $m           = $cfg['margins'] ?? [15, 15, 15];
        $top    = (float)($m[0] ?? 15);
        $right  = (float)($m[1] ?? 15);
        $left   = (float)($m[2] ?? 15);
        $bottom = $top; // конвенция cfg['margins'] — [top,right,left], отдельного bottom нет
        $pageCss = "<style>@page{size:{$format}{$orientation};margin:{$top}mm {$right}mm {$bottom}mm {$left}mm}</style>";

        // Гарантируем charset=utf-8 в <head> — иначе Chromium может угадать
        // кодировку неверно при чтении с диска и испортить кириллицу
        if (!preg_match('/<meta\s+charset/i', $html)) {
            if (preg_match('/<head[^>]*>/i', $html)) {
                $html = preg_replace('/(<head[^>]*>)/i', '$1<meta charset="utf-8">' . $pageCss, $html, 1);
            } else {
                $html = '<!DOCTYPE html><html><head><meta charset="utf-8">' . $pageCss . '</head><body>'
                      . $html . '</body></html>';
            }
        } else {
            $html = preg_replace('/(<meta\s+charset[^>]*>)/i', '$1' . $pageCss, $html, 1);
        }

        $tmpDir = $cfg['tmp_dir'] ?: sys_get_temp_dir();
        $token  = bin2hex(random_bytes(8));
        $htmlFile = rtrim($tmpDir, '/') . "/pform2_{$token}.html";
        $pdfFile  = rtrim($tmpDir, '/') . "/pform2_{$token}.pdf";

        if (file_put_contents($htmlFile, $html) === false) {
            throw new \RuntimeException("Не удалось создать временный файл: {$htmlFile}");
        }

        // proc_open с argv-массивом (не shell_exec со строкой) — аргументы не
        // проходят через shell, поэтому спецсимволы в путях не нужно экранировать
        // и не могут быть интерпретированы оболочкой.
        $cmd = [
            $bin,
            '--headless=new',
            '--no-sandbox',
            '--disable-gpu',
            '--disable-dev-shm-usage',
            // --no-pdf-header-footer убирает дату/URL/номер страницы, которые
            // Chrome иначе печатает в каждом углу страницы (как в диалоге печати
            // браузера). Флаг --print-to-pdf-no-header НЕ делает этого — несмотря
            // на похожее имя, он относится к другому (HTTP-заголовкам), проверено
            // эмпирически: с ним одним дата/URL/номер страницы всё равно печатались.
            '--no-pdf-header-footer',
            '--print-to-pdf=' . $pdfFile,
            'file://' . $htmlFile,
        ];

        $process = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($process)) {
            @unlink($htmlFile);
            throw new \RuntimeException("Не удалось запустить Chromium: {$bin}");
        }
        fclose($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);

        @unlink($htmlFile);

        if ($exitCode !== 0 || !is_readable($pdfFile) || filesize($pdfFile) === 0) {
            @unlink($pdfFile);
            throw new \RuntimeException(
                "Chromium не создал PDF (код выхода {$exitCode}). " .
                'Если бинарник установлен как snap-пакет, он может не видеть системный ' .
                'sys_get_temp_dir() (обычно /tmp) — укажите доступный каталог через ' .
                "cfg['tmp_dir'] (например, домашнюю директорию). Вывод Chromium: " .
                trim($stderr)
            );
        }

        $pdfBytes = (string)file_get_contents($pdfFile);
        @unlink($pdfFile);

        return $this->outputPdfBytes($pdfBytes, $cfg);
    }

    /**
     * Находит бинарник Chromium/Chrome: явный путь из cfg → PATH (which) →
     * известные абсолютные пути частых установок (snap, обычный apt-пакет).
     */
    private function findChromiumBinary(string $override): string
    {
        if ($override !== '') {
            if (!is_executable($override)) {
                throw new \RuntimeException("chromium_path указан, но не исполняемый файл: {$override}");
            }
            return $override;
        }

        foreach (['chromium', 'chromium-browser', 'google-chrome', 'google-chrome-stable'] as $name) {
            $found = trim((string)shell_exec('command -v ' . escapeshellarg($name) . ' 2>/dev/null'));
            if ($found !== '' && is_executable($found)) {
                return $found;
            }
        }

        foreach (['/snap/bin/chromium', '/usr/bin/chromium', '/usr/bin/chromium-browser',
                  '/usr/bin/google-chrome', '/usr/bin/google-chrome-stable'] as $path) {
            if (is_executable($path)) {
                return $path;
            }
        }

        throw new \RuntimeException(
            'Chromium/Chrome не найден. PDF-экспорт через engine=\'chromium\' требует ' .
            'установленный браузер (apt install chromium-browser, snap install chromium, ' .
            'или Google Chrome) — либо укажите путь явно через cfg[\'chromium_path\'].'
        );
    }

    /**
     * Единая раздача готовых PDF-байт по dest (используется chromium-движком;
     * TCPDF-путь раздаёт через собственный $pdf->Output(), который делает то же
     * самое внутри себя).
     */
    private function outputPdfBytes(string $bytes, array $cfg): ?string
    {
        $dest = $cfg['dest'] ?? 'I';
        $file = $cfg['filepath'] ?: 'report.pdf';

        if ($dest === 'S') {
            return $bytes;
        }
        if ($dest === 'F') {
            file_put_contents($file, $bytes);
            return null;
        }

        $disposition = $dest === 'D' ? 'attachment' : 'inline';
        header('Content-Type: application/pdf');
        header('Content-Length: ' . strlen($bytes));
        header("Content-Disposition: {$disposition}; filename=\"" . basename($file) . '"');
        echo $bytes;
        return null;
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

            $formatted = $this->formatValue($raw, $chunk);
            // __rownum__ — единственное поле, которое полностью контролирует
            // сам движок (не автор шаблона): движок точно знает, что там
            // всегда короткое число. Авторы шаблонов исторически задают этой
            // колонке слишком узкую ширину (напр. 20px, рассчитанную ещё до
            // того как появился обязательный padding между колонками, см.
            // .pf2-blk) — из-за word-break:break-all двузначный номер тогда
            // переносится посимвольно ("1"/"0"), что выглядит хуже, чем
            // слитый текст. nowrap гарантирует, что само число никогда не
            // разорвётся — в редком случае нехватки места оно чуть перекроет
            // соседнюю ячейку, но останется читаемым целиком, а не разбитым.
            //
            // {$__rownum__,N} — автор шаблона может явно указать, на сколько
            // цифр рассчитан номер строки (напр. до 999 строк → N=3). min-width
            // в ch (ширина символа "0" в текущем шрифте) резервирует под это
            // точное место — при достаточной ширине колонки перекрытия вообще
            // не будет, а не просто "как повезёт".
            if ($fieldName === '__rownum__') {
                $digits = (int)($chunk['digits'] ?? 0);
                $style  = 'white-space:nowrap' . ($digits > 0 ? ";min-width:{$digits}ch;display:inline-block" : '');
                $formatted = "<span style=\"{$style}\">{$formatted}</span>";
            } elseif (!empty($chunk['nowrap'])) {
                // {$field:nowrap} — тот же приём, но по явному запросу автора
                // шаблона для любого поля (не только __rownum__). Нужен, потому
                // что .pf2-blk форсирует word-break:break-all на всех td (см.
                // startDocument()) — заголовки/названия в шапке отчёта иначе
                // переносятся посимвольно на узких колонках. В отличие от
                // __rownum__ здесь нет min-width — просто "не рвать это поле".
                $formatted = '<span style="white-space:nowrap">' . $formatted . '</span>';
            }
            $out[] = $formatted;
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
        if ($this->blockTables) {
            $lname = strtolower($name);
            $st = $this->blockStyles[$lname] ?? '';
            // table-layout:fixed — колонки держат заданную ширину, не расширяются от контента
            // word-wrap:break-word — длинный текст переносится, не ломает ширину колонки
            if (!$st) $st = 'border-collapse:collapse';
            if (strpos($st, 'table-layout') === false) $st .= ';table-layout:fixed';
            if (strpos($st, 'word-wrap') === false) $st .= ';word-wrap:break-word';
            // pf2-blk — общий класс для CSS-правила из startDocument() (padding
            // между колонками), см. комментарий там.
            return "<table style=\"{$st}\" class=\"pf2-blk {$cls}\">\n{$html}</table>\n";
        }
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
        $result = TemplateCompiler::parseHtmlBlocks($html);
        $blocks = $result[0]; $compiled = $result[1]; $blockRows = $result[2];
        // Мержим, не перезаписываем — include() не должен терять стили первого шаблона
        $this->blockStyles = array_merge($this->blockStyles, $result[3] ?? []);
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

    // page-break-inside:avoid — строки блока не разрываются между печатными страницами
    private function rebuildHtmlShell(): void
    {
        $css = "@media print {\n\t@page { margin: 0; }\n\ttbody, table { page-break-inside: avoid; }\n}";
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
