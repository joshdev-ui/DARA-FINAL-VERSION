"""
render_pages.py — turn every schema-comparison HTML page into a PNG using
headless Chrome. Calls Chrome with a real argument list so no shell quoting
can mangle the output paths.

    python -I tools/render_pages.py <folder> <port>
"""
import shutil
import subprocess
import sys
import tempfile
from pathlib import Path

CHROME_CANDIDATES = [
    r"C:\Program Files (x86)\Google\Chrome\Application\chrome.exe",
    r"C:\Program Files\Google\Chrome\Application\chrome.exe",
    r"C:\Program Files (x86)\Microsoft\Edge\Application\msedge.exe",
]

folder = Path(sys.argv[1]).resolve()
port = sys.argv[2] if len(sys.argv) > 2 else "8090"
png_dir = folder / "png"
png_dir.mkdir(exist_ok=True)

chrome = next((c for c in CHROME_CANDIDATES if Path(c).exists()), None)
if not chrome:
    sys.exit("No Chrome/Edge found to render with.")

# tidy any earlier mis-named output
for stray in folder.glob("png$*.png"):
    stray.unlink()

pages = sorted(folder.glob("*.html"))
ok = 0
for page in pages:
    out = png_dir / (page.stem + ".png")
    profile = Path(tempfile.mkdtemp(prefix="dara_shot_"))
    cmd = [
        chrome, "--headless=new", "--disable-gpu", "--no-sandbox", "--hide-scrollbars",
        f"--user-data-dir={profile}",
        "--force-device-scale-factor=2", "--window-size=1400,2000",
        f"--screenshot={out}",
        f"http://127.0.0.1:{port}/{page.name}",
    ]
    # 2x scale on a 1400x2000 window; tall tables are handled below by a taller window
    r = subprocess.run(cmd, capture_output=True, text=True, encoding="utf-8", errors="replace")
    shutil.rmtree(profile, ignore_errors=True)
    if out.exists() and out.stat().st_size > 0:
        # trim the empty space below the content (window is taller than every page)
        try:
            from PIL import Image
            with Image.open(out) as im:
                im = im.convert("RGB")
                w, h = im.size
                bg = im.getpixel((w - 3, h - 3))
                px = im.load()
                last = h - 1
                step = 4 if w > 2000 else 2  # sample every few px horizontally
                while last > 0:
                    row = [px[x, last] for x in range(0, w, step)]
                    if any(abs(p[0] - bg[0]) + abs(p[1] - bg[1]) + abs(p[2] - bg[2]) > 18 for p in row):
                        break
                    last -= 1
                bottom = min(h, last + int(h * 0.012) + 8)
                im.crop((0, 0, w, bottom)).save(out, optimize=True)
        except Exception as e:  # cropping is cosmetic; never fail the render for it
            print(f"       (crop skipped: {e})")
        ok += 1
        print(f"  ok   {out.name:38s} {out.stat().st_size:>8,} bytes")
    else:
        print(f"  FAIL {page.name}\n       {r.stderr.strip()[-300:]}")

print(f"rendered {ok} of {len(pages)} pages -> {png_dir}")
