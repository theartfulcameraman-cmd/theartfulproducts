"""Web versions of The Deccan Cliffhanger (Inspire India, Nov 2026) frame videos.
Originals: _incoming/deccan-cliffhanger/ (WhatsApp copies, 464x832, not in git). For sharper results replace
them with the phone originals under the same names and run again. Run: python tools/media_deccan.py"""
import subprocess
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
SRC, VID, IMG = ROOT / "_incoming/deccan-cliffhanger", ROOT / "site/assets/video", ROOT / "site/assets/img/events/deccan-cliffhanger"
IMG.mkdir(parents=True, exist_ok=True)
run = lambda *a: subprocess.run(["ffmpeg", "-v", "error", "-y", *map(str, a)], check=True)

# one film: (clip, start, seconds used); played at 2/3 speed (60 fps source), 0.4 s crossfades
CUT = [("05", 0.6, 3.2), ("02", 0.3, 3.2), ("04", 1.6, 2.6), ("06", 0.1, 2.6), ("00", 0.2, 1.8), ("01", 0.2, 1.8), ("05", 3.6, 2.4)]
FADE, SLOW = 0.4, 1.5
inp, flt = [], []
for i, (c, s, d) in enumerate(CUT):
    inp += ["-ss", s, "-t", d, "-i", SRC / f"dc-{c}.mp4"]
    flt.append(f"[{i}:v]setpts={SLOW}*(PTS-STARTPTS),fps=30,scale=464:832,setsar=1,format=yuv420p,settb=1/30[v{i}]")
last, t = "v0", CUT[0][2] * SLOW
for i in range(1, len(CUT)):
    flt.append(f"[{last}][v{i}]xfade=transition=fade:duration={FADE}:offset={t - FADE:.3f}[x{i}]")
    last, t = f"x{i}", t - FADE + CUT[i][2] * SLOW
run(*inp, "-filter_complex", ";".join(flt), "-map", f"[{last}]", "-an", "-c:v", "libx264", "-preset", "slow", "-crf", 25,
    "-pix_fmt", "yuv420p", "-movflags", "+faststart", VID / "deccan-frame.mp4")

# stills: (clip, time, crop w:h:x:y)
STILLS = {"frame": ("05", 2.3, "464:600:0:170"), "terrain": ("02", 1.9, "300:300:60:530")}
for n, (c, s, crop) in STILLS.items():
    run("-ss", s, "-i", SRC / f"dc-{c}.mp4", "-frames:v", 1, "-vf", f"crop={crop}", "-q:v", 3, IMG / f"{n}.jpg")
run("-ss", 1.5, "-i", VID / "deccan-frame.mp4", "-frames:v", 1, "-q:v", 4, VID / "deccan-frame.jpg")
print(f"{t:.1f}s film, {(VID / 'deccan-frame.mp4').stat().st_size // 1024} KB")
