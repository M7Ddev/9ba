"""Regenerate the app icons in public/icons from scripts/icon.html.

    python scripts/make-icons.py path/to/chrome

Needs Pillow and any Chromium browser. Only for changing the logo: the icons
are committed, so a normal build never runs this.
"""
import pathlib
import subprocess
import sys
import tempfile

from PIL import Image, ImageChops

BROWN = (0x6F, 0x4E, 0x37)
HERE = pathlib.Path(__file__).resolve().parent
OUT = HERE.parent / "public" / "icons"

# name: (pixels, share of the width the word fills). Android may crop a
# "maskable" icon to a circle, so that one keeps the word well inside.
ICONS = {
    "icon-192.png": (192, 0.78),
    "icon-512.png": (512, 0.78),
    "maskable-512.png": (512, 0.62),
    "apple-touch-icon.png": (180, 0.76),
    "favicon-64.png": (64, 0.88),
}

with tempfile.TemporaryDirectory(ignore_cleanup_errors=True) as tmp:
    shot = pathlib.Path(tmp) / "logo.png"
    subprocess.run(
        [sys.argv[1], "--headless=new", f"--user-data-dir={tmp}/profile", "--hide-scrollbars",
         "--window-size=2000,1400", "--virtual-time-budget=15000", f"--screenshot={shot}",
         (HERE / "icon.html").as_uri()],
        check=True, capture_output=True, timeout=120,
    )
    page = Image.open(shot).convert("RGB")

page = page.crop((0, 0, 2000, 1300))
word = page.crop(ImageChops.difference(page, Image.new("RGB", page.size, BROWN)).getbbox())

OUT.mkdir(parents=True, exist_ok=True)
for name, (size, share) in ICONS.items():
    width = round(size * share)
    scaled = word.resize((width, round(word.height * width / word.width)), Image.LANCZOS)
    icon = Image.new("RGB", (size, size), BROWN)
    icon.paste(scaled, ((size - width) // 2, (size - scaled.height) // 2))
    icon.save(OUT / name, optimize=True)
    print(name, size)
