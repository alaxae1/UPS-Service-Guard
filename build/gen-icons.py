#!/usr/bin/env python3
"""Generate the Lucide SVG sprite used by the WebGUI.

Usage: build/gen-icons.py <lucide-static/icons dir> <output sprite.svg>
Icons come from lucide-static (ISC license, https://lucide.dev).
"""
import re
import sys
from pathlib import Path

ICONS = [
    "battery-charging", "battery-warning", "zap", "plug", "server", "box", "monitor",
    "terminal", "shield", "shield-alert", "play", "rotate-ccw", "flask-conical", "history",
    "settings", "triangle-alert", "circle-check", "clock", "gauge", "activity", "power",
    "layers", "list-ordered", "plus", "trash-2", "save", "refresh-cw", "search", "x", "info",
    "cpu", "pause", "file-text", "chevron-down",
]


def main() -> int:
    src, out = Path(sys.argv[1]), Path(sys.argv[2])
    parts = ['<svg xmlns="http://www.w3.org/2000/svg" style="display:none">',
             "<!-- Lucide icons (ISC license) https://lucide.dev -->"]
    for name in ICONS:
        text = (src / f"{name}.svg").read_text(encoding="utf-8")
        body = re.search(r"<svg[^>]*>\s*(.*)</svg>", text, re.S).group(1)
        body = re.sub(r"\s+", " ", body).strip()
        parts.append(f'<symbol id="i-{name}" viewBox="0 0 24 24">{body}</symbol>')
    parts.append("</svg>")
    out.write_text("\n".join(parts) + "\n", encoding="utf-8")
    return 0


if __name__ == "__main__":
    sys.exit(main())
