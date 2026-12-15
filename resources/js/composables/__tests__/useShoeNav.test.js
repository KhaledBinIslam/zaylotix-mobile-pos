import { beforeEach, describe, expect, it, vi } from 'vitest';

// the shoe counter's one list of buttons (home cards + laptop sidebar) is built here: it must build for every switch, or both screens go blank
const page = { url: '/app/home', props: {} };
vi.mock('@inertiajs/vue3', () => ({ usePage: () => page }));
vi.mock('@/composables/useI18n', () => ({ useI18n: () => ({ t: (k) => k }) }));

import { useShoeNav } from '../useShoeNav';

const keys = (features, user = { role: 'owner' }) => {
    page.props = { features, auth: { user }, shop: { id: 1 } };
    return useShoeNav().items.value.map((i) => i.key);
};

describe('useShoeNav', () => {
    beforeEach(() => { globalThis.route = (name) => '/' + name; });

    it('builds the list with the due ledger and without the khata button by default', () => {
        const list = keys(['shoe_quick', 'reports']);
        expect(list).toContain('due');
        expect(list).not.toContain('khata');
    });

    it('adds the Daily Khata only where the button is switched on and reports exist', () => {
        expect(keys(['shoe_quick', 'reports', 'shoe_daily_khata'])).toContain('khata');
        expect(keys(['shoe_quick', 'shoe_daily_khata'])).not.toContain('khata');
        expect(keys(['shoe_quick', 'reports', 'shoe_daily_khata'], { role: 'staff', permissions: ['pos'] })).not.toContain('khata');
    });

    it('drops the due ledger for a shop that never sells on due', () => {
        const list = keys(['shoe_quick', 'reports', 'no_due_sales']);
        expect(list).not.toContain('due');
        expect(list).toContain('pos');
    });
});
