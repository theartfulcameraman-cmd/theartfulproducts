"""Web versions of the first real product photos (Dec 2026, temporary until a proper shoot).
Originals: _incoming/products-dec-2026/ (not in git). Square crops in pixels: (left, top, size).
To replace a photo, save the new one over the same file name in site/assets/img/products/.
Run: python tools/media_products.py"""
from pathlib import Path
from PIL import Image, ImageOps

ROOT = Path(__file__).resolve().parent.parent
SRC = ROOT / "_incoming/products-dec-2026"
OUT = ROOT / "site/assets/img/products"

PHOTOS = {
    "trail-round-1":  ("39", 70, 270, 800),    # round, from above
    "trail-round-2":  ("40", 50, 230, 840),    # round, angled
    "trail-square-1": ("43", 30, 175, 900),    # square, from above
    "trail-square-2": ("41", 0, 180, 960),     # square, angled
    "trail-hex-1":    ("45", 0, 200, 960),     # hexagon, from above
    "trail-hex-2":    ("46", 0, 190, 960),     # hexagon, angled
    "medal-holder-white-1": ("47", 0, 225, 960),
    "medal-holder-trail-1": ("49", 0, 190, 960),   # standing
    "medal-holder-trail-2": ("48", 0, 140, 960),   # flat, both parts
}
for name, (src, x, y, s) in PHOTOS.items():
    im = ImageOps.exif_transpose(Image.open(SRC / f"{src}.jpg")).convert("RGB").crop((x, y, x + s, y + s))
    im.save(OUT / f"{name}.jpg", "JPEG", quality=84, optimize=True, progressive=True)
    print(name, im.size, (OUT / f"{name}.jpg").stat().st_size // 1024, "KB")
