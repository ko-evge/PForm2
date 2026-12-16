# PForm3 — notes from PForm2 practice

Working notes, not user documentation. Written 2026-12-16 while adding Excel export to PForm2.

## The problem PForm2 cannot solve by itself

PForm2 (like the original PFORM, 1992) keeps the engine free of layout knowledge: a template is a set
of independent blocks, each its own HTML table with its own column widths. That freedom is what makes
the engine small and flexible — and it is also why reports "drift":

- A subtotal block is correct on its own, but printed under a different table (a short-mode table
  instead of the full-mode one it was copied from) its columns sit under the wrong headings. Neither the
  template nor the engine can see this: only the calling script knows which blocks it prints together.
- The first PFORM used one grid for the whole template, so this could not happen. PForm2 gave that up
  when blocks became independent.
- It surfaced when we added Excel export: one sheet has one column grid, so blocks of different widths
  cannot be placed on it without either extra merged columns or guessing.

What exists today (PForm2 + IMS):

- Excel export from the finished HTML on a shared grid built from the column edges of all blocks
  (`HtmlToXlsx`, tolerance 15 px, the densest rows define the grid).
- `HtmlToXlsx::diagnose()` — lists blocks whose edges do not fit; in IMS `?format=gridcheck` on every
  report and `scripts/check_report_grids.sh` run it for all reports, modes and groupings.
- A documentation rule (README, "Keep column edges aligned across blocks").

This catches the mistake after the fact, in the output. It cannot prevent it.

## Idea for PForm3: a grid declared by the template

Remove the cause instead of catching the effect. The template declares its grid once, in `{config}`:

```
columns = 60,70,200,70,80,80
```

and a block places its fields on that grid ("fields 1–2", "field 3", "fields 4–6") instead of giving
pixel widths. Then:

- A block cannot be wider or narrower than the table next to it; the engine computes every width.
- Short/full variants are different ways to fill the same grid, not different tables.
- Excel export needs no guessing or tolerance: the grid is the sheet's column set, a block's field is a
  merged range over grid columns, the densest block needs no merges.
- Editor2 draws the grid and snaps cells to it.

Open questions for a design decision:

- One grid per template or several (a report with a 6-column table and a different appendix)?
- How do old PForm2 templates migrate — converted automatically (derive the grid from the widest block,
  snap other blocks to it) or kept working unchanged?
- Pagination estimates depend on row height, not columns — unchanged.
- The text (ESC) engine already works on a character grid; keep it separate or share the idea?

Do not start before the owner decides; PForm2 stays the supported version meanwhile.

## Other findings from the Excel work (for the same release)

- Typed cells: the engine knows which fields are numbers and dates (`:fN`, `:date`, `:num`) and marks them
  for the converter instead of having it guess from the text (`ReportEngine::$typedCells`, off by default).
- Print-only blocks (page footers, repeated column headers) are skipped in Excel by name — a template-level
  flag ("print only") would be cleaner than a fixed list of names.
- One report run can flush its output (`ob_flush`) to show progress; any wrapper around the output must
  collect all chunks and act at the end.
