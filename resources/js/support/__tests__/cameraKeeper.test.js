import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest';
import { installCameraKeeper, isIOSDevice } from '../cameraKeeper';

// a tiny fake camera: a track that can be cloned and stopped, and a MediaStream that just holds tracks
class FakeTrack {
    constructor(root) { this.readyState = 'live'; this.root = root || this; this.clones = []; }
    clone() { const t = new FakeTrack(this.root); this.root.clones.push(t); return t; }
    stop() { this.readyState = 'ended'; }
    addEventListener() {}
}
class FakeStream { constructor(tracks) { this.tracks = tracks; } getVideoTracks() { return this.tracks; } }

function makeNav(ua = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X)') {
    const root = { current: null };
    const getUserMedia = vi.fn(async () => { root.current = new FakeTrack(); return new FakeStream([root.current]); });
    return { nav: { userAgent: ua, maxTouchPoints: 5, mediaDevices: { getUserMedia } }, getUserMedia, root };
}

describe('cameraKeeper', () => {
    beforeEach(() => { vi.useFakeTimers(); globalThis.MediaStream = FakeStream; });
    afterEach(() => { vi.useRealTimers(); delete globalThis.MediaStream; });

    it('only installs on an iPhone/iPad', () => {
        expect(isIOSDevice({ userAgent: 'Mozilla/5.0 (Linux; Android 14)', maxTouchPoints: 5 })).toBe(false);
        expect(isIOSDevice({ userAgent: 'Mozilla/5.0 (Macintosh; Intel Mac OS X)', maxTouchPoints: 5 })).toBe(true); // iPadOS
        const { nav } = makeNav('Mozilla/5.0 (Linux; Android 14)');
        expect(installCameraKeeper({ nav, win: null })).toBeNull();
    });

    it('asks the browser once, then reuses the live camera for every later scan', async () => {
        const { nav, getUserMedia } = makeNav();
        const handle = installCameraKeeper({ nav, win: null });
        const video = { video: { facingMode: 'environment' } };

        const s1 = await nav.mediaDevices.getUserMedia(video);
        s1.getVideoTracks()[0].stop(); // the scanner closes
        const s2 = await nav.mediaDevices.getUserMedia(video);
        s2.getVideoTracks()[0].stop();
        const s3 = await nav.mediaDevices.getUserMedia(video);

        expect(getUserMedia).toHaveBeenCalledTimes(1);
        expect(s3.getVideoTracks()[0].readyState).toBe('live');
        expect(handle.active).toBe(true);
    });

    it('stops the real camera after the idle time, and asks again afterwards', async () => {
        const { nav, getUserMedia, root } = makeNav();
        const handle = installCameraKeeper({ nav, win: null, idleMs: 1000 });
        const s = await nav.mediaDevices.getUserMedia({ video: { facingMode: 'environment' } });
        s.getVideoTracks()[0].stop();
        expect(root.current.readyState).toBe('live'); // kept warm

        vi.advanceTimersByTime(1001);
        expect(root.current.readyState).toBe('ended');
        expect(handle.active).toBe(false);

        await nav.mediaDevices.getUserMedia({ video: { facingMode: 'environment' } });
        expect(getUserMedia).toHaveBeenCalledTimes(2);
    });

    it('does not stop the camera while a scanner is still using it', async () => {
        const { nav, root } = makeNav();
        installCameraKeeper({ nav, win: null, idleMs: 1000 });
        await nav.mediaDevices.getUserMedia({ video: { facingMode: 'environment' } }); // never stopped
        vi.advanceTimersByTime(5000);
        expect(root.current.readyState).toBe('live');
    });

    it('leaves audio requests and a different camera alone', async () => {
        const { nav, getUserMedia } = makeNav();
        installCameraKeeper({ nav, win: null });
        await nav.mediaDevices.getUserMedia({ video: true, audio: true });
        expect(getUserMedia).toHaveBeenCalledTimes(1);
        await nav.mediaDevices.getUserMedia({ video: { facingMode: 'environment' } });
        await nav.mediaDevices.getUserMedia({ video: { facingMode: 'user' } }); // front camera: a real request
        expect(getUserMedia).toHaveBeenCalledTimes(3);
    });

    it('asks again when the kept camera has died (iOS pauses it in the background)', async () => {
        const { nav, getUserMedia, root } = makeNav();
        installCameraKeeper({ nav, win: null });
        await nav.mediaDevices.getUserMedia({ video: { facingMode: 'environment' } });
        root.current.readyState = 'ended';
        await nav.mediaDevices.getUserMedia({ video: { facingMode: 'environment' } });
        expect(getUserMedia).toHaveBeenCalledTimes(2);
    });
});
