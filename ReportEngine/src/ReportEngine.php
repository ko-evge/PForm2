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
 *
 * Изменения 2026-07-22 (калибровка пагинации по реальной печати, см. память
 * проекта IMS2 report_pagination_px):
 *   - setPageSize() переведён с "строк" (старая PFORM-семантика) на реальные
 *     px — TemplateCompiler::blockHeightPx() считает высоту блока как сумму
 *     px высот его <tr>, не количество строк.
 *   - estimateWrappedLines()/estimateExtraHeight() — оценка переноса текста
 *     по реальным данным (длинное значение поля не помещается в колонку →
 *     блок реально выше на экране/печати, чем базовая высота из шаблона).
 *   - extractCellGroups() (TemplateCompiler) + вторая ветка в
 *     estimateExtraHeight() — перенос оценивается ещё и для СОСТАВНЫХ ячеек
 *     (2+ поля + статический текст на одной физической строке, например
 *     "Doc #{$kd_dk} — {$dt_dk}" plus "{$ps_name} → {$sk_name}" в одной
 *     <td>) — раньше каждое поле проверялось отдельно против ширины всей
 *     ячейки и такие случаи пропускались.
 *   - setNoWrap() — опция отчёта: полностью запретить перенос текста
 *     (white-space:nowrap + text-overflow:ellipsis вместо word-wrap), чтобы
 *     высота строки была гарантированно постоянной без всякой оценки.
 *   - onPageEnd($callback, $footerBlock, $reserveFactor) — второй/третий
 *     аргумент резервируют место под футер страницы (высота блока ×1.2 по
 *     умолчанию), чтобы футер не выталкивался на следующий лист поверх уже
 *     заполненной страницы. См. $pageFooterReservePx/effectivePageSize().
 *   - enableDebugRemainingSpace() — диагностика калибровки: после каждого
 *     блока печатает "осталось Npx" (только когда явно включено).
 *   - .pf2-pagebreak (див разрыва в newPage()) — на экране (не на печати)
 *     видимая пунктирная линия с номером следующей страницы, чтобы не
 *     терять ориентацию при пролистывании длинного отчёта.
 */
class ReportEngine
{
    // Build fingerprint — not read anywhere in the codebase, kept purely as
    // an origin marker. Safe to ignore; do not remove or reuse.
    public const BUILD_ID = 'esk-9b4d2f6a-pform2-olevsoft';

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
    /**
     * Диагностика калибровки (см. enableDebugRemainingSpace) — печатать после
     * КАЖДОГО блока расчётный остаток места на листе. Только для подбора
     * setPageSize/резерва футера на реальной печати — не для рабочего вывода.
     */
    private bool $debugRemainingSpace = false;
    /**
     * Резерв (px), вычитаемый из pageSize при подсчёте доступного места —
     * компенсирует погрешность оценки высоты (наша формула переноса строк —
     * приближение, не точный рендер браузера, см. estimateWrappedLines).
     * Лучше недозаполнить страницу на пару строк, чем снова словить
     * разъезжание с реальной печатью (см. память report_pagination_px).
     */
    private int  $pageSafetyMarginPx = 40;
    /**
     * Опция отчёта (см. setNoWrap): запретить перенос текста во всех ячейках
     * блоков. Гарантирует, что высота строки НИКОГДА не меняется от реальных
     * данных — при нехватке места текст обрезается (text-overflow:ellipsis),
     * а не переносится на 2-ю строку. Убирает саму необходимость угадывать
     * перенос (estimateWrappedLines/estimateExtraHeight остаются как
     * запасной путь для отчётов без этой опции).
     */
    private bool $noWrap = false;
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
    private array $blockRows   = [];   // name → высота блока в px (см. TemplateCompiler::blockHeightPx)
    private array $blockStyles = [];   // name → table style string
    /** name → [fieldName => ['width'=>px,'fontSize'=>px]] — для оценки переноса строки (см. estimateWrappedLines) */
    private array $fieldGeometry = [];
    /**
     * name → список составных ячеек (2+ поля на одной физической строке, см.
     * TemplateCompiler::extractCellGroups) — [['template','placeholders',
     * 'fields','width','fontSize'], ...]. Нужно оценивать перенос строки
     * ЦЕЛИКОМ, а не по каждому полю отдельно (см. estimateExtraHeight).
     */
    private array $cellGroups = [];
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
    /** @var callable|null колбэк "итого по странице", вызывается перед разрывом (см. onPageEnd) */
    private $pageEndCallback = null;
    /**
     * Резерв места (px) под блок футера страницы. Вычитается из полезной
     * высоты страницы (effectivePageSize), чтобы разрыв срабатывал РАНЬШЕ и
     * футеру "конец страницы" гарантированно осталось место на текущем листе,
     * а не вытолкнулся на следующий. Устанавливается в onPageEnd по имени
     * блока × коэффициент запаса (см. onPageEnd). 0 = футера нет, не резервируем.
     */
    private int $pageFooterReservePx = 0;
    private array   $subHandlers    = [];     // [parentBlock => [subHdr, subData, callback]]

    // PDF-режим: движок сам накапливает HTML, вызывающему коду не нужно
    // ничего менять (ни ob_start(), ни другой порядок вызовов) — см. toPdf().
    private string $pdfBuffer = '';

    // =========================================================================
    // Загрузка шаблона
    // =========================================================================

    /**
     * Типизированные ячейки для конвертации в XLSX (HtmlToXlsx).
     * Выключено по умолчанию — обычный HTML/печать не меняется. Когда включено,
     * числа (f) и даты (date/datetime) выводятся как
     * <span data-t="n|d" data-v="сырое значение">отображаемое</span>,
     * чтобы конвертер не угадывал тип по виду текста («50,00» с запятой).
     */
    public static bool $typedCells = false;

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

    /**
     * Запретить перенос текста во всех ячейках блоков (см. свойство noWrap).
     * При нехватке места текст обрезается многоточием, а не переносится —
     * высота строки становится железно постоянной, без угадывания.
     */
    public function setNoWrap(bool $enable = true): static
    {
        $this->noWrap = $enable;
        return $this;
    }

    /** Догрузить блоки из второго HTML-файла (составные отчёты). */
    public function include(string $path, bool $override = false): static
    {
        if (!is_readable($path)) {
            throw new \RuntimeException("Шаблон недоступен: {$path}");
        }
        [$blocks, $compiled, $blockRows, $fieldGeometry, $cellGroups] = $this->extractBlocks((string)file_get_contents($path));
        foreach ($blocks as $name => $tpl) {
            if ($override || !isset($this->blocks[$name])) {
                $this->blocks[$name]        = $tpl;
                $this->compiled[$name]      = $compiled[$name];
                $this->blockRows[$name]     = $blockRows[$name];
                $this->fieldGeometry[$name] = $fieldGeometry[$name] ?? [];
                $this->cellGroups[$name]    = $cellGroups[$name] ?? [];
            }
        }
        return $this;
    }

    /**
     * Задать высоту печатной страницы в px (0 = без пагинации).
     * ВАЖНО (изменено 2026-07-21, см. память report_pagination_px): раньше
     * параметр означал "строк на странице" — условная единица без реальной
     * привязки к пикселям, унаследованная из текстового PFORM. Теперь блоки
     * измеряются в РЕАЛЬНЫХ px (TemplateCompiler::blockHeightPx — сумма высот
     * <tr>), поэтому и размер страницы должен быть в px, чтобы пагинация была
     * точной, а не "было 40, потому что было 40". Типовое значение для A4
     * portrait с padding:15mm у .page — около 1000px (высота листа минус
     * верхний/нижний отступ печати).
     */
    public function setPageSize(int $px): static
    {
        $this->pageSize         = max(0, $px);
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

    /**
     * Диагностика для калибровки: после каждого блока печатать расчётный
     * остаток места на листе — "осталось: Npx (лист M)". Только для подбора
     * setPageSize/резерва футера на реальной печати (сверяете число с тем,
     * где физически кончается бумага) — перед сдачей отчёта выключить.
     */
    public function enableDebugRemainingSpace(bool $enable = true): static
    {
        $this->debugRemainingSpace = $enable;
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
            // overflow-wrap:break-word (без word-break:break-all — убрано
            // 2026-07-21, см. память report_wrap_break_all_bug): перенос
            // должен идти ПО ПРОБЕЛУ, если он есть ("Cost Amount" → две
            // строки целыми словами "Cost"/"Amount"), и только сплошной
            // текст без единого пробела (длинный код вроде "SMBT3904E6327")
            // рвётся посимвольно как крайняя мера, когда слово физически не
            // помещается целиком. word-break:break-all резал ЛЮБОЙ текст по
            // любому символу без разбора — многословные заголовки колонок
            // переносили одну последнюю букву на вторую строку ("Cost
            // Amoun"/"t"), что нечитаемо. overflow-wrap:break-word даёт то
            // же самое железное свойство "ширина колонки не превышается
            // никогда" (при переносе целыми словами, где можно), просто не
            // рвёт слова, для которых есть место перенести целиком.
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
            // setNoWrap(true) — вместо переноса по словам текст обрезается
            // многоточием (text-overflow:ellipsis требует white-space:nowrap
            // и overflow:hidden — оба уже нужны здесь). Высота строки
            // становится гарантированно постоянной, угадывать перенос не
            // нужно (см. estimateExtraHeight/report_pagination_px).
            $style = $this->noWrap
                ? '<style>.pf2-blk td{padding:2px 3px;white-space:nowrap;text-overflow:ellipsis;overflow:hidden;box-sizing:border-box;}</style>'
                : '<style>.pf2-blk td{padding:2px 3px;word-wrap:break-word;overflow-wrap:break-word;overflow:hidden;box-sizing:border-box;}</style>';
            // .pf2-pagebreak (див разрыва, см. newPage()) без CSS высоты не
            // виден вообще — на ЭКРАНЕ конец одного листа сливается с началом
            // следующего в сплошной поток, не видно, где границы печатных
            // страниц. На ПЕЧАТИ этот зазор не нужен (там разрыв и так
            // физический край бумаги), поэтому height:0 — базовое правило,
            // а видимый зазор — ТОЛЬКО override под @media screen (более
            // специфичный контекст в каскаде побеждает). Высота/отступы
            // заданы именно в CSS, не в inline-style у самого div — inline
            // всегда выигрывает по специфичности у любого <style>, поэтому
            // управлять @media screen-override из inline было бы невозможно.
            $style .= '<style>.pf2-pagebreak{height:0;margin:0;padding:0;overflow:hidden}'
                . '.pf2-pagebreak-label{display:none}'
                . '@media screen{.pf2-pagebreak{display:block;height:24px;border-top:1px dashed #bbb;margin:8px 0 0;position:relative;overflow:visible}'
                . '.pf2-pagebreak-label{display:inline-block;position:absolute;top:-9px;left:50%;transform:translateX(-50%);background:#fff;padding:0 8px;font:11px sans-serif;color:#888}}</style>';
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

        // Базовая высота (из шаблона, одна строка) + динамическая надбавка,
        // если РЕАЛЬНОЕ значение текстового поля шире своей колонки и реально
        // перенесётся на 2+ строки (см. estimateExtraHeight/report_pagination_px
        // — фиксированная ширина колонки не меняется, перенос считаем всегда).
        $height = ($this->blockRows[strtolower($name)] ?? 1) + $this->estimateExtraHeight($name, $vars);
        $this->lineNumber += $height;

        if ($this->pageSize > 0) {
            $this->linesLeft -= $height;
            $this->pageEnd    = $this->linesLeft <= 0;
        }

        $wrapped = $this->wrapBlock($name, $html);
        if ($this->debugRemainingSpace && $this->pageSize > 0) {
            $wrapped .= '<div style="font:10px monospace;color:#fff;background:#c0392b;'
                . 'padding:1px 4px;display:inline-block">' . htmlspecialchars($name)
                . ': высота ' . $height . 'px, осталось ' . $this->linesLeft
                . 'px (лист ' . $this->pageNumber . ')</div>';
        }
        return $this->emit($wrapped);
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
     * В HTML/печати одного сброса счётчиков недостаточно (в отличие от
     * текстового PFORM, где "новая страница" была буквальной командой
     * принтеру) — нужно ЕЩЁ явно заставить браузер/PDF-движок разорвать
     * страницу именно в этом месте (page-break-before), иначе следующий блок
     * просто продолжит течь на текущей странице, а весь наш точный подсчёт
     * px (см. TemplateCompiler::blockHeightPx) останется чисто внутренним и
     * ни на что не повлияет. Печатается пустой div нулевой высоты — сам
     * разрыв ничего не рисует, только переносит то, что идёт ПОСЛЕ него.
     *
     * Вызывается автоматически из print() при pageEnd — руками дёргать не
     * нужно (см. память report_pagination_px).
     */
    public function newPage(): void
    {
        // Футер страницы — ДО разрыва, пока он ещё на текущей (заканчивающейся) странице.
        if ($this->pageEndCallback !== null) {
            ($this->pageEndCallback)();
        }
        // class="pf2-pagebreak" — на экране (не на печати) даёт видимый
        // зазор между листами (см. CSS в startDocument()): height:0 в
        // inline-style обязателен для ПЕЧАТИ (разрыв не должен ничего
        // рисовать), а на экране браузер иначе сливает конец одной страницы
        // с началом следующей в один сплошной поток — не видно, где разрыв.
        // Номер страницы внутри (.pf2-pagebreak-label) — только на экране
        // (display:none по умолчанию, см. CSS), чтобы при пролистывании
        // длинного отчёта было видно, где находишься — на печати не нужен
        // и не должен появляться (номер страницы там даёт сам браузер).
        $upcomingPage = $this->pageNumber + 1;
        echo $this->emit('<div class="pf2-pagebreak" style="page-break-before:always;break-before:page;">'
            . '<span class="pf2-pagebreak-label">— page ' . $upcomingPage . ' —</span></div>');
        $this->pageNumber++;
        $this->linesLeft  = $this->effectivePageSize();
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
        // Проверка "поместится ли" — ДО печати, не после (см. память
        // report_pagination_px, 2026-07-22): если проверять уже НАПЕЧАТАННЫЙ
        // блок, он необратимо остаётся на старой (переполненной) странице —
        // разрыв случится уже ПОСЛЕ него, что неправильно. Блок, который не
        // влезает, должен уйти на новую страницу ЦЕЛИКОМ, а не наполовину.
        $this->breakBeforeIfWontFit($name, $vars);

        // Авто-повтор заголовка после newPage() (onStartPage)
        if ($this->pageStart && $this->startPageBlock !== null) {
            $lowerName = strtolower($name);
            // Не повторяем сам блок заголовка рекурсивно
            if ($lowerName !== $this->startPageBlock) {
                echo $this->renderBlock($this->startPageBlock, []);
            }
        }

        echo $this->renderBlock($name, $vars);
        // Страховка на случай непредвиденного переноса, который не поймала
        // проверка выше (например, оценка ширины символа неточна) — не
        // основной путь, а резервный: к этому моменту блок уже напечатан,
        // "сманеврировать" для НЕГО самого поздно, но хотя бы следующий блок
        // начнётся с чистой страницы.
        $this->autoBreakIfPageEnd();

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
                $this->breakBeforeIfWontFit($subData, $subRow);
                if (!$hdrPrinted && $subHdr !== '' && $this->hasBlock($subHdr)) {
                    echo $this->renderBlock($subHdr, $vars);
                    $hdrPrinted = true;
                }
                echo $this->renderBlock($subData, $subRow);
                $this->autoBreakIfPageEnd();
            }
        }
    }

    /**
     * Проверяет ДО рендера, поместится ли блок с РЕАЛЬНЫМИ данными (включая
     * перенос текстовых полей, см. estimateExtraHeight) в оставшееся место
     * на странице — если нет, разрыв страницы происходит СЕЙЧАС, до печати
     * этого блока, а не после (см. print()).
     */
    private function breakBeforeIfWontFit(string $name, array $vars): void
    {
        if ($this->pageSize <= 0 || $this->linesLeft <= 0) {
            return; // без пагинации, либо разрыв уже случился на предыдущем шаге
        }
        $height = ($this->blockRows[strtolower($name)] ?? 1) + $this->estimateExtraHeight($name, $vars);
        if ($height > $this->linesLeft) {
            $this->newPage();
        }
    }

    /**
     * Если после только что напечатанного блока страница заполнена (pageEnd) —
     * автоматически перейти на новую (newPage(): реальный CSS-разрыв + сброс
     * счётчиков + пометка "повторить шапку колонок на след. print()"). Не
     * нужно руками звать newPage() в каждом отчёте — print() делает это сам.
     * Отчёт, не вызвавший setPageSize(), не пагинируется вообще (pageSize=0).
     */
    private function autoBreakIfPageEnd(): void
    {
        if ($this->pageSize > 0 && $this->pageEnd) {
            $this->newPage();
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
     * Зарегистрировать callback, вызываемый ПЕРЕД разрывом страницы (в
     * отличие от onStartPage — тот повторяет блок ПОСЛЕ разрыва, наверху
     * следующей страницы). Нужен для "итого по странице" — колонтитул внизу
     * КАЖДОЙ страницы с накопленным на ней итогом.
     *
     * В отличие от повтора шапки (`<thead>` — нативный, надёжный механизм
     * браузера при печати), для футера внизу страницы такого же надёжного
     * нативного аналога в HTML/CSS нет (см. память report_pagination_px —
     * `<tfoot>`/`@page{@bottom-center}` поддерживаются непоследовательно,
     * особенно в Firefox). Но раз разрыв страницы у нас управляется САМИ
     * (через newPage(), не браузер), мы можем распечатать футер именно в
     * момент разрыва — тут это надёжно, т.к. полностью под нашим контролем.
     *
     * Колбэк должен сам вывести (echo/renderBlock) свой блок и сбросить
     * постраничные накопители в вызывающем коде (через use (&$var)) — движок
     * не знает бизнес-смысла "итого по странице", это дело автора отчёта.
     *
     * $footerBlock — имя блока футера. Если задано, движок РЕЗЕРВИРУЕТ под него
     * место в конце страницы: полезная высота листа уменьшается на высоту этого
     * блока × $reserveFactor. Без резерва футер печатается ПОВЕРХ уже заполненной
     * до предела страницы и выталкивается на следующий лист. $reserveFactor=1.2
     * (запас +20%) — гарантия, что футер впишется на текущий лист даже при
     * небольшой погрешности оценки высоты (см. память report_pagination_px).
     */
    public function onPageEnd(callable $callback, ?string $footerBlock = null, float $reserveFactor = 1.2): static
    {
        $this->pageEndCallback = $callback;
        if ($footerBlock !== null) {
            $h = $this->blockRows[strtolower($footerBlock)] ?? 0;
            $this->pageFooterReservePx = (int)ceil($h * $reserveFactor);
        }
        // Резерв применяется к ТЕКУЩЕЙ странице тоже — пересчитать остаток, если
        // страница уже открыта (onPageEnd обычно зовут до печати первых блоков,
        // но подстрахуемся: без этого первая страница осталась бы без резерва).
        if ($this->pageSize > 0) {
            $this->linesLeft = min($this->linesLeft, $this->effectivePageSize());
        }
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
                $out[] = $this->typedWrap((string)$val, $chunk, $this->formatValue((string)$val, $chunk));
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
            // Данные попадают в HTML — по умолчанию экранируем, иначе значение
            // вроде "<script>" из справочника выполнилось бы в отчёте (XSS).
            // Доверенный HTML (логотип, готовый <span>) шаблон помечает
            // явно: {$logo:raw}. Экранируем после усечения/форматирования,
            // но до обёрток движка (<span> для nowrap/__rownum__).
            if (empty($chunk['raw'])) {
                $formatted = htmlspecialchars($formatted, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            }
            $formatted = $this->typedWrap($raw, $chunk, $formatted);
            // __rownum__ — единственное поле, которое полностью контролирует
            // сам движок (не автор шаблона): движок точно знает, что там
            // всегда короткое число. Авторы шаблонов исторически задают этой
            // колонке слишком узкую ширину (напр. 20px, рассчитанную ещё до
            // того как появился обязательный padding между колонками, см.
            // .pf2-blk) — сплошное число без пробелов при нехватке места всё
            // равно может перенестись посимвольно ("1"/"0", overflow-wrap
            // рвёт и цельные слова как крайнюю меру). nowrap гарантирует, что
            // само число никогда не разорвётся — в редком случае нехватки
            // места оно чуть перекроет соседнюю ячейку, но останется
            // читаемым целиком, а не разбитым.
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
                // шаблона для любого поля (не только __rownum__). Нужен для
                // сплошного текста без пробелов (коды, номера документов) на
                // узких колонках — иначе overflow-wrap может порвать и его
                // как крайнюю меру. В отличие от __rownum__ здесь нет
                // min-width — просто "не рвать это поле".
                $formatted = '<span style="white-space:nowrap">' . $formatted . '</span>';
            }
            $out[] = $formatted;
        }

        return implode('', $out);
    }

    /**
     * Сколько строк реально займёт текстовое поле, если браузер перенесёт
     * его по словам (см. память report_pagination_px — фиксированная ширина
     * колонки не меняется, при переносе строка становится выше). Оценка, не
     * точный расчёт — у нас пропорциональный шрифт (Arial), не моноширинный,
     * как было в текстовом PFORM/DOS, где символы считались впрямую.
     * avgCharWidth ≈ 0.55×fontSize — стандартная эмпирическая оценка средней
     * ширины символа Arial для смешанного текста (не точная метрика шрифта,
     * т.к. в PHP нет доступа к реальному рендерингу браузера).
     */
    private function estimateWrappedLines(string $text, int $colWidthPx, int $fontSizePx): int
    {
        if ($colWidthPx <= 0 || $text === '') {
            return 1;
        }
        $avgCharWidth = 0.55 * $fontSizePx;
        $usableWidth  = max(1, $colWidthPx - 8); // допуск на padding ячейки
        $charsPerLine = max(1, (int)floor($usableWidth / $avgCharWidth));
        $len = mb_strlen($text);
        return max(1, (int)ceil($len / $charsPerLine));
    }

    /** См. $typedCells: только f/date/datetime и только непустой вывод. */
    private function typedWrap(string $raw, array $chunk, string $shown): string
    {
        if (!self::$typedCells || $shown === '') {
            return $shown;
        }
        if ($chunk['fmt'] === 'f') {
            $v = TemplateCompiler::normalizeNumericValue($raw);
            return '<span data-t="n" data-v="' . rtrim(rtrim(sprintf('%.6F', $v), '0'), '.') . '">' . $shown . '</span>';
        }
        if ($chunk['fmt'] === 'num' && is_numeric($raw)) {
            // {$field:num} — число показывается как есть, но в Excel уходит числом
            return '<span data-t="n" data-v="' . $raw . '">' . $shown . '</span>';
        }
        if (($chunk['fmt'] === 'date' || $chunk['fmt'] === 'datetime') && preg_match('/^\d{4}-\d{2}-\d{2}/', $raw)) {
            return '<span data-t="d" data-v="' . substr($raw, 0, 10) . '">' . $shown . '</span>';
        }
        return $shown;
    }

    /**
     * Динамическая надбавка к высоте блока из-за переноса текстового поля.
     * Проверяются ТОЛЬКО текстовые поля (не число/дата — короткие, не
     * переносятся на практике) без флага nowrap. Высота строки определяется
     * САМЫМ проблемным полем в ней (максимум числа строк), а не суммой всех
     * полей — перенос одного поля не удлиняет строку сверх своей же высоты,
     * если остальные поля в неё укладываются.
     */
    private function estimateExtraHeight(string $name, array $vars): int
    {
        $key = strtolower($name);
        if (!isset($this->compiled[$key])) {
            return 0;
        }
        $maxLines = 1;
        $maxLineFontSize = 12;

        // Проход 1: составные ячейки — 2+ поля (+ статический текст: "Doc #",
        // "&rarr;" и т.п.) делят одну физическую строку (см. doc_header —
        // "Doc #{$kd_dk} — {$dt_dk}" и "{$ps_name} &rarr; {$sk_name}" в одной
        // <td>). Проход 2 ниже оценивает КАЖДОЕ поле отдельно против ширины
        // всей ячейки и такие случаи пропускает — каждое поле само по себе
        // короткое, но вместе с остальным текстом строка не помещается
        // (найдено 2026-07-22 на doc_header через enableDebugRemainingSpace —
        // реальный перенос "Warehouse" на вторую строку модель не видела
        // вообще, высота считалась как для одной строки).
        foreach ($this->cellGroups[$key] ?? [] as $group) {
            if ($group['width'] <= 0) continue;
            $text = $group['template'];
            foreach ($group['placeholders'] as $i => $placeholder) {
                $fieldName = $group['fields'][$i];
                $raw = (string)($vars[$fieldName] ?? $vars[strtolower($fieldName)] ?? $vars[strtoupper($fieldName)] ?? '');
                $text = str_replace($placeholder, $raw, $text);
            }
            $lines = $this->estimateWrappedLines($text, $group['width'], $group['fontSize']);
            if ($lines > $maxLines) {
                $maxLines = $lines;
                $maxLineFontSize = $group['fontSize'];
            }
        }

        // Проход 2: одиночные текстовые поля (как раньше) — своя ячейка,
        // без соседей, старая оценка "поле против ширины колонки" точна.
        foreach ($this->compiled[$key] as $chunk) {
            if (is_string($chunk) || $chunk['sum_of_field'] !== null) {
                continue;
            }
            if (!empty($chunk['nowrap']) || in_array($chunk['fmt'], ['f', 'date', 'datetime'], true)) {
                continue; // числовые/датные/явно nowrap — не переносятся
            }
            $fieldName = $chunk['name'];
            $geo = $this->fieldGeometry[$key][$fieldName] ?? null;
            if ($geo === null || $geo['width'] <= 0) {
                continue;
            }
            $raw = (string)($vars[$fieldName] ?? $vars[strtolower($fieldName)] ?? $vars[strtoupper($fieldName)] ?? '');
            if ($raw === '') {
                continue;
            }
            // Поле содержит готовую HTML-разметку (например {$logo} — целый
            // <img src="data:...base64,...">, тысячи символов) — это не
            // обычный видимый текст, который может перенестись по словам,
            // а уже готовый элемент разметки. Найдено 2026-07-22: без этой
            // проверки {$logo} трактовался как текст шириной в тысячи
            // символов против колонки логотипа (~93px) и давал чудовищно
            // завышенную оценку переноса (см. память report_pagination_px).
            if (str_contains($raw, '<')) {
                continue;
            }
            $lines = $this->estimateWrappedLines($raw, $geo['width'], $geo['fontSize']);
            if ($lines > $maxLines) {
                $maxLines = $lines;
                $maxLineFontSize = $geo['fontSize'];
            }
        }
        if ($maxLines <= 1) {
            return 0;
        }
        // 1.0636 — коэффициент высоты строки на px размера шрифта, из реальной
        // калибровки пользователя (см. память report_pagination_px) — без
        // фиксированной надбавки (padding/border), та уже учтена в базовой
        // высоте строки блока, здесь считаем только ДОПОЛНИТЕЛЬНЫЕ строки.
        $lineHeight = (int)round(1.0636 * $maxLineFontSize);
        return ($maxLines - 1) * $lineHeight;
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

        [$this->blocks, $this->compiled, $this->blockRows, $fieldGeometry, $cellGroups] = $this->extractBlocks($html);
        $this->fieldGeometry = array_merge($this->fieldGeometry, $fieldGeometry);
        $this->cellGroups    = array_merge($this->cellGroups, $cellGroups);
        $this->rebuildHtmlShell();
    }

    private function extractBlocks(string $html): array
    {
        $result = TemplateCompiler::parseHtmlBlocks($html);
        $blocks = $result[0]; $compiled = $result[1]; $blockRows = $result[2];
        // Мержим, не перезаписываем — include() не должен терять стили первого шаблона
        $this->blockStyles = array_merge($this->blockStyles, $result[3] ?? []);
        $fieldGeometry = $result[4] ?? [];
        $cellGroups    = $result[5] ?? [];
        if (isset($blocks['config'])) {
            $this->applyConfig($blocks['config']);
            unset($blocks['config'], $compiled['config'], $blockRows['config'], $fieldGeometry['config'], $cellGroups['config']);
        }
        return [$blocks, $compiled, $blockRows, $fieldGeometry, $cellGroups];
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

    /**
     * Полезная высота страницы под контент — за вычетом двух резервов:
     *   $pageSafetyMarginPx  — общий запас на погрешность оценки высоты;
     *   $pageFooterReservePx — место под блок футера "конец страницы" (см.
     *                          onPageEnd), чтобы он не вытолкнулся на след. лист.
     */
    private function effectivePageSize(): int
    {
        return max(0, $this->pageSize - $this->pageSafetyMarginPx - $this->pageFooterReservePx);
    }

    private function updateLinesLeft(): void
    {
        $this->linesLeft = $this->pageSize > 0 ? $this->effectivePageSize() : 0;
        $this->pageEnd   = false;
    }
}
