# XLSX prototype (HTML report -> XLSX)

Throwaway Python prototype (2026-12-16) that checks the "common column grid" idea:
all blocks of a PForm2 report are put on one fine grid of columns built from the
column boundaries of every block (tolerance 15 px, densest block wins), so blocks of
different widths line up in Excel. Print-only blocks are skipped, numbers become numbers.

Run: `python3 html2xlsx.py in.html out.xlsx [tolerance_px]` (needs openpyxl).
`samples/` — real HTML of receiving_register (full/short), sale_register, stock_summary and the XLSX produced.

The production converter is to be written in PHP (ZipArchive, no dependencies); this
prototype is the reference to compare against. Numbers are detected by appearance here;
the real engine should emit data-t / data-v attributes.
