#!/usr/bin/env python3
"""Build the short PDF reference from docs/reference_en.md (Markdown -> HTML -> headless Chromium).

Usage: python3 tools/build_reference_pdf.py [output.pdf]
Needs the `markdown` Python package and a `chromium` binary. The temporary HTML
is written next to the output (sandboxed Chromium cannot read /tmp).
"""
import subprocess, sys
from pathlib import Path
import markdown

root = Path(__file__).resolve().parent.parent
src = root / "docs" / "reference_en.md"
out = Path(sys.argv[1]).resolve() if len(sys.argv) > 1 else root / "docs" / "pform2_reference_en.pdf"
html = out.with_suffix(".tmp.html")

body = markdown.Markdown(extensions=["tables", "fenced_code"]).convert(src.read_text(encoding="utf-8"))
css = ("body{font-family:sans-serif;font-size:11pt;line-height:1.45;max-width:760px;margin:auto}"
       "h1{font-size:20pt;margin-bottom:2px}h2{font-size:13pt;margin-top:20px;border-bottom:1px solid #ccc}"
       "table{border-collapse:collapse;margin:8px 0}td,th{border:1px solid #bbb;padding:3px 8px;text-align:left}"
       "pre{background:#f4f4f4;padding:8px;font-size:9.5pt}code{font-family:monospace}"
       "blockquote{background:#f0f4ff;border-left:4px solid #4a6fd0;margin:8px 0;padding:2px 12px}")
html.write_text(f'<!DOCTYPE html><html><head><meta charset="utf-8"><title>PForm2 — Report Engine Reference</title>'
                f'<style>{css}</style></head><body>{body}</body></html>', encoding="utf-8")
try:
    subprocess.run(["chromium", "--headless", "--no-sandbox", "--disable-gpu",
                    f"--print-to-pdf={out}", "--print-to-pdf-no-header", f"file://{html}"],
                   check=True, capture_output=True, timeout=90)
finally:
    html.unlink(missing_ok=True)
print("wrote", out)
