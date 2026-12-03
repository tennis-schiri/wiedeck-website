"""Create smaller browser images from the existing approved artwork, preserving geometry and alpha."""
from pathlib import Path
from PIL import Image, ImageChops

ROOT = Path(__file__).resolve().parents[1] / "public"
SOURCES = [
    "logos/mw-hauptlogo-hell-clean.png",
    "logos/mw-hauptlogo-dunkel-clean.png",
    "logos/mw-symbol-light.png",
    "logos/mw-symbol-dark.png",
    "logos/tn-overview-score.png",
    "logos/tn-overview-clubdisplay.png",
    "logos/tn-overview-tournament.png",
    "logos/tn-overview-umpire.png",
    "logos/tennilo-founders-tf12-light.png",
    "logos/tennilo-founders-tf12-dark.png",
    "logos/tennis-schiri-on-light.png",
    "logos/tennis-schiri.png",
    "media/score-demo-phone.png",
    "media/score-demo-scoreboard.png",
    "media/michael-wiedeck-persoenlich.jpg",
    "logos/mw-watermark-original.png"
]
total_original = total_optimized = 0
for relative in SOURCES:
    path = ROOT / relative
    out = path.with_name(path.stem + "-perf.webp")
    with Image.open(path) as original:
        image = original.convert("RGBA" if "A" in original.getbands() or "transparency" in original.info else "RGB")
        # Brand lettering and graphic screenshots remain lossless.
        # Only the large metallic hero and photograph use high-quality WebP;
        # alpha is preserved exactly, and the original PNG/JPEG remains available.
        lossy = path.name.startswith("mw-hauptlogo-") or path.suffix.lower() == ".jpg"
        image.save(out, "WEBP", lossless=not lossy, quality=92 if lossy else 100, method=6, exact=True, alpha_quality=100)
        with Image.open(out) as check:
            assert check.size == image.size, relative
            if image.mode == "RGBA":
                assert check.convert("RGBA").getchannel("A").tobytes() == image.getchannel("A").tobytes(), relative
            if not lossy:
                # Transparent RGB values are immaterial; check visible compositing.
                if image.mode == "RGBA":
                    for background in ("#111920", "#f4f6f7"):
                        a = Image.new("RGBA", image.size, background)
                        b = a.copy()
                        a.alpha_composite(image)
                        b.alpha_composite(check.convert("RGBA"))
                        assert ImageChops.difference(a.convert("RGB"), b.convert("RGB")).getbbox() is None, relative
                else:
                    assert check.convert("RGB").tobytes() == image.tobytes(), relative
    total_original += path.stat().st_size
    total_optimized += out.stat().st_size
    print(f"{relative}: {path.stat().st_size} -> {out.stat().st_size} bytes")
assert total_optimized < total_original, (total_original, total_optimized)
print(f"Image bundle: {total_original} -> {total_optimized} bytes ({100*(1-total_optimized/total_original):.1f}% smaller)")
