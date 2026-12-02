/**
 * One camera-scanner setup, shared by every place that opens one.
 *
 * Khaled: "camera dhorle aro first jate scan hoi". Two things made
 * every frame expensive:
 *
 *   - the decoder was handed 1920x1080. That is four times the pixels of
 *     720p, on a phone, for a barcode held a hand's width from the lens
 *     where 720p already resolves the bars far better than they need.
 *   - with no format list it tries EVERY symbology it knows on each
 *     frame, nearly all of which a shoe shop will never print.
 *
 * The shop's own stickers are CODE_128 (ArticleBarcode builds them);
 * EAN/UPC stay for bought-in goods that arrive already barcoded, and QR
 * because the same sheet is used for payment codes. The rest are
 * dropped, so a frame costs a fraction of what it did and fps 15 is
 * actually reachable instead of aspirational.
 *
 * Liberty Bali, 2026-12-02 — "mbl camera dia onk beshi somoy nicche … onek dhore rakhte hocche": three more things, all measured
 * (tests/QA/browser/camera-speed.js, a synthetic camera showing a real CODE_128 label):
 *
 *   - disableFlip. After every frame it could not read, html5-qrcode flips the picture and decodes it AGAIN (meant for a mirrored
 *     front camera). A back camera is never mirrored, and a bar code reads the same either way, so that second pass only doubled
 *     the work of every miss.
 *   - 25 fps instead of 15: the gap between two decodes was 66 ms of pure waiting.
 *   - continuous autofocus is asked for. A label a hand's width from the lens is exactly where a phone camera hunts; many default
 *     to a single focus pass. (An unsupported constraint under `advanced` is simply ignored by the browser.)
 *
 * The picture's geometry — where the decoder looks, how many pixels it gets — is in support/scanBoxSize.js and app.css (#reader).
 *
 * Kept here because the POS, the clothing POS, the smart-scan sheet and the rest each built their own copy, and copies of a tuning
 * decision drift apart the first time one of them is touched.
 */
export function scannerFormats(Html5QrcodeSupportedFormats) {
    return [
        Html5QrcodeSupportedFormats.CODE_128,
        Html5QrcodeSupportedFormats.EAN_13,
        Html5QrcodeSupportedFormats.EAN_8,
        Html5QrcodeSupportedFormats.UPC_A,
        Html5QrcodeSupportedFormats.UPC_E,
        Html5QrcodeSupportedFormats.QR_CODE,
    ];
}

/** The per-scan options: see this file's own note for why 720p, 25 fps and no flipping. */
export function scannerOptions(qrbox) {
    return {
        fps: 25,
        qrbox,
        disableFlip: true,
        videoConstraints: {
            facingMode: 'environment',
            width: { ideal: 1280 },
            height: { ideal: 720 },
            advanced: [{ focusMode: 'continuous' }],
        },
    };
}
