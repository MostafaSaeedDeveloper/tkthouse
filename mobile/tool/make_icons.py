"""Builds every launcher icon from the official TKT House favicon (public/favicon.ico, 256 px "tkt" mark).

Run from mobile/:  python3 tool/make_icons.py
The favicon is the only official source available in the repo; there is no vector master yet, so the glyph is
upscaled with smoothing. Replace SOURCE with a vector/1024 px export from the brand files before store submission.
"""
from pathlib import Path
from PIL import Image, ImageFilter, ImageDraw
import json

ROOT = Path(__file__).resolve().parents[1]
SOURCE = ROOT.parent / 'public' / 'favicon.ico'
YELLOW = (255, 200, 21)  # sampled from the official favicon
BLACK = (11, 11, 11)


def glyph_mask(size: int) -> Image.Image:
    """Alpha mask of the yellow 'tkt' glyph, cropped to its bounds and scaled so its width is `size`."""
    ico = Image.open(SOURCE)
    ico.size = (256, 256)
    src = ico.convert('RGBA')
    px = src.load()
    m = Image.new('L', src.size, 0)
    mp = m.load()
    for y in range(src.height):
        for x in range(src.width):
            r, g, b, a = px[x, y]
            # "yellowness": high red+green, low blue; anti-aliased edges keep partial values
            v = max(0, min(255, int(((r + g) / 2 - b) * 1.25))) if a > 0 else 0
            mp[x, y] = v * a // 255
    m = m.crop(m.getbbox())
    big = m.resize((m.width * 8, m.height * 8), Image.LANCZOS).filter(ImageFilter.GaussianBlur(3))
    big = big.point(lambda v: 0 if v < 70 else 255 if v > 185 else int((v - 70) * 255 / 115))
    h = round(size * big.height / big.width)
    return big.resize((size, h), Image.LANCZOS)


def compose(canvas: int, glyph_width: float, bg, fg=YELLOW, rounded=0.0) -> Image.Image:
    img = Image.new('RGBA', (canvas, canvas), (0, 0, 0, 0))
    if bg is not None:
        base = Image.new('RGBA', (canvas, canvas), bg + (255,))
        if rounded:
            mask = Image.new('L', (canvas, canvas), 0)
            ImageDraw.Draw(mask).rounded_rectangle([0, 0, canvas - 1, canvas - 1], radius=int(canvas * rounded), fill=255)
            img.paste(base, (0, 0), mask)
        else:
            img = base
    g = glyph_mask(int(canvas * glyph_width))
    layer = Image.new('RGBA', g.size, fg + (255,))
    img.paste(layer, ((canvas - g.width) // 2, (canvas - g.height) // 2), g)
    return img


def android():
    res = ROOT / 'android' / 'app' / 'src' / 'main' / 'res'
    dens = {'mdpi': 1, 'hdpi': 1.5, 'xhdpi': 2, 'xxhdpi': 3, 'xxxhdpi': 4}
    for d, f in dens.items():
        out = res / f'mipmap-{d}'
        out.mkdir(exist_ok=True)
        legacy = int(48 * f)
        compose(legacy, 0.62, BLACK, rounded=0.22).save(out / 'ic_launcher.png')
        compose(legacy, 0.62, BLACK, rounded=0.5).save(out / 'ic_launcher_round.png')
        fg = int(108 * f)  # adaptive layers are 108 dp; the visible safe zone is the central 66 dp
        compose(fg, 0.40, None).save(out / 'ic_launcher_foreground.png')
        compose(fg, 0.40, None, fg=(255, 255, 255)).save(out / 'ic_launcher_monochrome.png')
    # Splash icon (Android 12+): 288 dp canvas, icon inside the 192 dp circle
    for d, f in dens.items():
        compose(int(288 * f), 0.36, None).save(res / f'mipmap-{d}' / 'splash_icon.png')


def ios():
    out = ROOT / 'ios' / 'Runner' / 'Assets.xcassets' / 'AppIcon.appiconset'
    contents = json.loads((out / 'Contents.json').read_text())
    master = compose(1024, 0.62, BLACK).convert('RGB')  # App Store icons must be opaque; iOS applies the mask
    for image in contents['images']:
        if 'filename' not in image:
            continue
        pt = float(image['size'].split('x')[0])
        scale = int(image['scale'].rstrip('x'))
        px = round(pt * scale)
        master.resize((px, px), Image.LANCZOS).save(out / image['filename'])
    # Launch screen logo (LaunchImage.imageset): yellow glyph on transparent, background is set in the storyboard
    li = ROOT / 'ios' / 'Runner' / 'Assets.xcassets' / 'LaunchImage.imageset'
    for name, w in (('LaunchImage.png', 120), ('LaunchImage@2x.png', 240), ('LaunchImage@3x.png', 360)):
        g = glyph_mask(w)
        layer = Image.new('RGBA', g.size, YELLOW + (255,))
        img = Image.new('RGBA', g.size, (0, 0, 0, 0))
        img.paste(layer, (0, 0), g)
        img.save(li / name)


def master():
    compose(1024, 0.62, BLACK).convert('RGB').save(ROOT / 'assets' / 'branding' / 'app_icon_1024.png')


if __name__ == '__main__':
    (ROOT / 'assets' / 'branding').mkdir(exist_ok=True)
    master()
    android()
    ios()
    print('icons written')
