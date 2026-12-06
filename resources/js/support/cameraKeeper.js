/**
 * iPhone only: keep the camera "warm" between scans so Safari stops asking for permission again and again.
 *
 * Liberty Bali (2026-12-05): "iphone e bar bar camera permission na cuje". Safari on iPhone shows its camera prompt on a getUserMedia() call
 * whenever no capture is running at that moment — and the scanner stops its capture every time it closes (after a scan that needs a size /
 * colour picked, after "✕", when the page changes), so the next 📷 asks again. The known remedy is to keep ONE capture alive and hand each
 * caller a clone of its track: a clone shares the permission and the already-running camera, and stopping the clone (which html5-qrcode does
 * on close) leaves the original running.
 *
 * What this does, and only on an iPhone/iPad (nothing changes on Android or a laptop):
 *   - getUserMedia({video}) without audio: the first call really asks the browser; its track is kept as the "keeper" and the caller gets a clone.
 *     Later calls for the same camera (back/front) get a fresh clone of the live keeper — no prompt, and the picture starts at once.
 *   - the keeper is stopped IDLE_MS after the last clone was stopped (the camera light goes off then), or when the page is left. After
 *     that, the next 📷 asks once more, which is the normal Safari behaviour.
 *   - anything else (audio, a dead keeper, another camera) goes straight to the real getUserMedia, untouched.
 *
 * The camera indicator stays on while the keeper waits (a few minutes at most): that is the price of not being asked every scan.
 */
export const IDLE_MS = 5 * 60 * 1000;

export function isIOSDevice(nav = typeof navigator !== 'undefined' ? navigator : null) {
    if (!nav) return false;
    const ua = String(nav.userAgent || '');
    // iPadOS Safari reports itself as a Mac — the touch points give it away
    return /iPhone|iPad|iPod/.test(ua) || (/Macintosh/.test(ua) && Number(nav.maxTouchPoints) > 1);
}

function facingOf(video) {
    if (!video || typeof video !== 'object') return 'any';
    const f = video.facingMode;
    if (!f) return 'any';
    if (typeof f === 'string') return f;
    return String(f.exact || f.ideal || (Array.isArray(f) ? f[0] : '') || 'any');
}

/** installs the wrapper once; returns a small handle (release / state) for tests and for a manual "turn the camera off". */
export function installCameraKeeper({ nav = typeof navigator !== 'undefined' ? navigator : null, idleMs = IDLE_MS, force = false, win = typeof window !== 'undefined' ? window : null } = {}) {
    const md = nav && nav.mediaDevices;
    if (!md || typeof md.getUserMedia !== 'function') return null;
    if (!force && !isIOSDevice(nav)) return null;
    if (md.__zxCameraKeeper) return md.__zxCameraKeeper;

    const nativeGetUserMedia = md.getUserMedia.bind(md);
    let keeper = null; // { track, facing, clones:Set, timer }

    function release() {
        if (!keeper) return;
        clearTimeout(keeper.timer);
        try { keeper.track.stop(); } catch { /* already stopped */ }
        keeper = null;
    }

    function armIdleTimer() {
        if (!keeper) return;
        clearTimeout(keeper.timer);
        if (keeper.clones.size === 0) keeper.timer = setTimeout(release, idleMs);
    }

    function handOut() {
        const k = keeper;
        clearTimeout(k.timer);
        const clone = k.track.clone();
        const realStop = clone.stop.bind(clone);
        k.clones.add(clone);
        clone.stop = () => {
            realStop();
            k.clones.delete(clone);
            if (keeper === k) armIdleTimer();
        };

        return new MediaStream([clone]);
    }

    md.getUserMedia = async (constraints) => {
        const video = constraints && constraints.video;
        if (!video || constraints.audio) return nativeGetUserMedia(constraints);

        const facing = facingOf(video);
        if (keeper && keeper.track.readyState === 'live' && keeper.facing === facing) return handOut();

        release();
        const stream = await nativeGetUserMedia(constraints);
        const track = stream.getVideoTracks()[0];
        if (!track) return stream;
        const k = { track, facing, clones: new Set(), timer: null };
        keeper = k;
        track.addEventListener?.('ended', () => { if (keeper === k) keeper = null; });

        return handOut();
    };

    if (win && win.addEventListener) win.addEventListener('pagehide', release);

    const handle = { release, get active() { return !!keeper; }, get clones() { return keeper ? keeper.clones.size : 0; } };
    md.__zxCameraKeeper = handle;

    return handle;
}
