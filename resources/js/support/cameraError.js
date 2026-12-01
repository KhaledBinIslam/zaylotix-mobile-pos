/**
 * Why the camera scanner could not start — as an i18n key, so the cashier is told the real reason (and what to do)
 * instead of one "camera not found" for everything. Liberty Bali, 2026-12: "mobile scanner kaj korchena" with no way to
 * tell a denied permission from a missing camera or a camera held by another app.
 */
export function cameraErrorKey(e, isSecure = typeof window !== 'undefined' ? window.isSecureContext : true) {
    const name = (e && (e.name || e.code)) || '';
    // html5-qrcode wraps the browser's error into a plain string ("Error getting userMedia, error = NotAllowedError: ..."), so the name is also looked for inside the text
    const msg = String((e && e.message) || e || '');
    if (!isSecure) return 'pos.camErr.insecure';
    if (/NotAllowed|PermissionDenied/.test(name + ' ' + msg) || /permission|denied|not allowed/i.test(msg)) return 'pos.camErr.denied';
    if (/NotFound|Overconstrained/.test(name + ' ' + msg) || /no camera|requested device not found|not found/i.test(msg)) return 'pos.camErr.none';
    if (/NotReadable|TrackStart/.test(name + ' ' + msg) || /could not start|in use|not readable/i.test(msg)) return 'pos.camErr.busy';
    return 'pos.camErr.other';
}
