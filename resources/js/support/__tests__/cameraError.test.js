import { describe, it, expect } from 'vitest';
import { cameraErrorKey } from '../cameraError.js';

describe('cameraErrorKey', () => {
    it('tells the real reason apart', () => {
        expect(cameraErrorKey({ name: 'NotAllowedError' }, true)).toBe('pos.camErr.denied');
        expect(cameraErrorKey('Permission denied', true)).toBe('pos.camErr.denied');
        expect(cameraErrorKey({ name: 'NotFoundError' }, true)).toBe('pos.camErr.none');
        expect(cameraErrorKey({ name: 'NotReadableError' }, true)).toBe('pos.camErr.busy');
        expect(cameraErrorKey({ name: 'Whatever' }, true)).toBe('pos.camErr.other');
    });
    it('also reads the name out of the wrapped html5-qrcode text', () => {
        expect(cameraErrorKey('Error getting userMedia, error = NotAllowedError: Permission denied', true)).toBe('pos.camErr.denied');
        expect(cameraErrorKey('Error getting userMedia, error = NotReadableError: Could not start video source', true)).toBe('pos.camErr.busy');
    });
    it('an insecure page (http) is reported first — the browser never offers a camera there', () => {
        expect(cameraErrorKey({ name: 'NotAllowedError' }, false)).toBe('pos.camErr.insecure');
    });
});
