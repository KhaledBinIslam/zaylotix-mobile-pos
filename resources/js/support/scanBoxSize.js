/**
 * The camera scanner's decode region (html5-qrcode's `qrbox`) — and the gold frame the cashier is told to fill.
 *
 * docs/ARTICLE_SERIES_PLAN.md §9: a long Code128 string (SMS-L-10001-NSXXZ-SIL) is a WIDE, SHORT strip; a square-ish crop clips its
 * ends when a cashier frames the whole sticker naturally and the decoder silently never sees the missing part. So the box is a wide
 * strip, as wide as the picture allows.
 *
 * Liberty Bali (2026-12-02): "scan hoi but onek dhore rakhte hocche camerar samne barcode label ta". Measured on a 390x844 phone
 * with a 9:16 camera picture: the gold frame sat 75px BELOW the region the decoder actually reads (the picture is as tall as its
 * aspect says and was pinned to the top of the screen, the frame was centred on the screen) — a label framed "in the frame" was
 * mostly outside the decoder's region and had to be hunted for. Fixed in app.css (the picture is centred) and here: ONE set of
 * numbers drives both the decoder's box (this file) and the drawn frame (.scan-frame in app.css) — change them together.
 */
export const SCAN_BOX = {
    widthRatio: 0.92, // of the picture's width …
    maxWidth: 480, //    … but never wider than this many screen pixels
    height: 170, //      screen pixels: a 1D barcode needs height for the decoder to cross all its bars, not much more
};

/**
 * The picture is laid out SCAN_SUPERSAMPLE times larger than the screen and scaled back down by CSS (see #reader in app.css):
 * html5-qrcode decodes the part of the picture inside the box at the box's size in CSS pixels, so a picture laid out at screen size
 * was decoded at about HALF the camera's own resolution — a barcode module of ~1px, which no decoder reads. Laid out at twice the
 * size the decoder gets the camera's own pixels, one to one. The box is therefore given in the enlarged space; this works the
 * factor out from the real layout, so a page that does not enlarge the picture (factor 1) gets a box of plain screen pixels.
 */
export const SCAN_SUPERSAMPLE = 2;

function layoutScale(viewfinderWidth) {
    if (typeof document === 'undefined') return 1;
    const wrap = document.getElementById('scanwrap');
    if (!wrap || !wrap.clientWidth) return 1;

    return Math.max(1, viewfinderWidth / wrap.clientWidth);
}

export function scanBoxSize(viewfinderWidth, viewfinderHeight, scale = layoutScale(viewfinderWidth)) {
    const box = {
        width: Math.floor(Math.min(viewfinderWidth * SCAN_BOX.widthRatio, SCAN_BOX.maxWidth * scale)),
        height: Math.floor(Math.min(viewfinderHeight * 0.5, SCAN_BOX.height * scale)),
    };
    // hand the box to the drawn frame in screen pixels, so the two can never differ — whatever shape the camera's picture turns out to be
    // (a laptop webcam is landscape, a phone's picture is portrait); the CSS falls back to the same numbers when this has not run
    if (typeof document !== 'undefined') {
        const wrap = document.getElementById('scanwrap');
        if (wrap) {
            wrap.style.setProperty('--scan-w', box.width / scale + 'px');
            wrap.style.setProperty('--scan-h', box.height / scale + 'px');
        }
    }

    return box;
}
