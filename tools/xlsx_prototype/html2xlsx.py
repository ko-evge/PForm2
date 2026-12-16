#!/usr/bin/env python3
"""Прототип: HTML отчёта PForm2 -> XLSX с общей мелкой сеткой колонок.
usage: html2xlsx.py in.html out.xlsx [tolerance_px]
"""
import re, sys
from html.parser import HTMLParser
from collections import Counter
import openpyxl, openpyxl.worksheet.properties
from openpyxl.styles import Font, Alignment, PatternFill, Border, Side
from openpyxl.utils import get_column_letter

PRINT_ONLY = {'page-footer', 'pagebreak'}   # блоки только для печати
NUM = re.compile(r'^-?\d{1,3}(?:[  ]\d{3})*,\d+$|^-?\d+,\d+$|^-?\d+$')


class P(HTMLParser):
    def __init__(s):
        super().__init__(convert_charrefs=True)
        s.blocks = []; s.cur = None; s.row = None; s.cell = None; s.depth = 0
    def handle_starttag(s, tag, a):
        a = dict(a)
        if tag == 'table' and 'pf2-blk' in a.get('class', ''):
            name = re.search(r'blk-([\w-]+)', a['class']).group(1)
            s.cur = {'name': name, 'rows': []}; s.blocks.append(s.cur)
        elif s.cur is not None:
            if tag == 'tr':
                s.row = {'style': a.get('style', ''), 'cells': []}; s.cur['rows'].append(s.row)
            elif tag in ('td', 'th') and s.row is not None:
                s.cell = {'style': a.get('style', ''), 'span': int(a.get('colspan', 1)), 'text': ''}
                s.row['cells'].append(s.cell)
            elif tag == 'img' and s.cell is not None:
                s.cell['img'] = True
            elif tag == 'br' and s.cell is not None:
                s.cell['text'] += '\n'
    def handle_endtag(s, tag):
        if tag in ('td', 'th'): s.cell = None
        elif tag == 'tr': s.row = None
        elif tag == 'table': s.cur = None
    def handle_data(s, d):
        if s.cell is not None: s.cell['text'] += d


def css(style, key):
    m = re.search(r'(?:^|;)\s*' + key + r':\s*([^;]+)', style)
    return m.group(1).strip() if m else None


def row_edges(row):
    """Границы колонок строки в px (накопленная ширина) + ширина каждой ячейки."""
    edges, x = [], 0
    for c in row['cells']:
        w = css(c['style'], 'width')
        w = float(w[:-2]) if w and w.endswith('px') else None
        c['w'] = w
        if w is None: return None
        x += w; edges.append(x); c['x1'] = x
    return edges


def main(src, dst, tol=15):
    p = P(); p.feed(open(src, encoding='utf8').read())
    blocks = [b for b in p.blocks if b['name'] not in PRINT_ONLY]
    # шапка таблицы повторяется на каждой странице печати — в Excel нужна одна
    seen, keep = set(), []
    for b in blocks:
        if b['name'].startswith('colhead'):
            key = (b['name'], tuple(c['text'] for r in b['rows'] for c in r['cells']))
            if key in seen: continue
            seen.add(key)
        keep.append(b)
    blocks = keep
    # 1. границы и ширина каждой строки
    totals = Counter()
    for b in blocks:
        for r in b['rows']:
            e = row_edges(r)
            r['edges'] = e; r['total'] = e[-1] if e else None
            if e: totals[round(e[-1])] += 1
    # целевая ширина — у самой густой строки (по ней идёт фильтр/сортировка в Excel)
    dens = Counter()
    for b in blocks:
        for r in b['rows']:
            if r['edges']: dens[(len(r['edges']), round(r['total']))] += 1
    T = max(dens, key=lambda k: (k[0], dens[k]))[1]
    # 2. объединение границ, приведённых к T, с допуском
    # самые густые строки (больше ячеек) задают сетку первыми; остальные
    # границы прижимаются к ним, если ближе допуска, иначе добавляются
    for b in blocks:
        for r in b['rows']:
            if r['edges']: r['k'] = None
    # опорная сетка — границы самых густых строк (как есть, без масштаба)
    maxc = max(len(r['edges']) for b in blocks for r in b['rows'] if r['edges'])
    dense = sorted({round(e) for b in blocks for r in b['rows'] if r['edges'] and len(r['edges']) == maxc for e in r['edges']})
    hits = lambda r, k: sum(any(abs(e * k - d) < tol for d in dense) for e in r['edges'])
    for b in blocks:
        for r in b['rows']:
            if r['edges']:
                k1, k2 = 1.0, T / r['total']
                # строка уже ложится на опорную сетку без масштаба — не трогаем;
                # иначе (шапка другой ширины) приводим к целевой ширине
                r['k'] = k1 if hits(r, k1) >= hits(r, k2) else k2
    rows_all = sorted((r for b in blocks for r in b['rows'] if r['edges']), key=lambda r: -len(r['edges']))
    grid = []
    for r in rows_all:
        for e in r['edges']:
            x = round(e * r['k'], 1)
            if not any(abs(x - g) < tol for g in grid):
                grid.append(x)
    grid = sorted(g for g in grid if g < T - tol) + [T]
    allb = grid
    snap = lambda x: min(range(len(grid)), key=lambda i: abs(grid[i] - x))
    print(f'target width {T}px, raw boundaries {len(allb)} -> grid {len(grid)} columns: {grid}')

    wb = openpyxl.Workbook(); ws = wb.active; ws.title = 'Report'
    prev = 0
    for i, g in enumerate(grid, 1):
        ws.column_dimensions[get_column_letter(i)].width = (g - prev) / 7
        prev = g
    thin = Side(style='thin', color='555555')
    xr = 1; merges = 0
    for b in blocks:
        for r in b['rows']:
            if not r['edges']: continue
            k = r['k']; left = 0
            for c in r['cells']:
                a = left; bidx = snap(c['x1'] * k); left = bidx + 1
                if bidx < a: bidx = a
                txt = c['text'].strip().replace('\xa0', ' ')
                cell = ws.cell(row=xr, column=a + 1)
                num = NUM.match(txt) and 'text-align:right' in c['style']
                if num:
                    cell.value = float(txt.replace(' ', '').replace(',', '.'))
                    dec = len(txt.split(',')[1]) if ',' in txt else 0
                    cell.number_format = '#,##0' + ('.' + '0' * dec if dec else '')
                elif txt:
                    cell.value = txt
                st = c['style']
                cell.font = Font(bold='font-weight:bold' in st, size=float((css(st, 'font-size') or '11px')[:-2]) * 0.75 + 2)
                al = css(st, 'text-align') or 'left'
                cell.alignment = Alignment(horizontal=al, vertical='center', wrap_text=(a == bidx and 'background-color' in st))
                bg = css(st, 'background-color')
                if bg and bg.startswith('#'):
                    cell.fill = PatternFill('solid', fgColor=bg[1:].ljust(6, '0')[:6] if len(bg) == 7 else ''.join(ch * 2 for ch in bg[1:]))
                if bidx > a:
                    ws.merge_cells(start_row=xr, start_column=a + 1, end_row=xr, end_column=bidx + 1); merges += 1
            h = css(r['style'], 'height')
            if any('background-color' in c['style'] and 'Alignment' for c in r['cells']) and len(r['cells']) > 1:
                h = None   # шапка таблицы: высота по переносу текста
            if h: ws.row_dimensions[xr].height = float(h[:-2]) * 0.75
            xr += 1
    ws.page_setup.orientation = 'landscape'
    ws.page_setup.fitToWidth = 1; ws.page_setup.fitToHeight = 0
    ws.sheet_properties.pageSetUpPr = openpyxl.worksheet.properties.PageSetupProperties(fitToPage=True)
    wb.save(dst)
    print(f'rows {xr-1}, merged ranges {merges}')


main(sys.argv[1], sys.argv[2], float(sys.argv[3]) if len(sys.argv) > 3 else 15)
