import { usePage } from '@inertiajs/vue3';
import { useI18n } from '@/composables/useI18n';
import { useToast } from '@/composables/useToast';
import { fetchWithSessionRetry } from '@/support/fetchWithSessionRetry';

/**
 * The memo's WhatsApp button for a shop that sends bills from its own
 * WhatsApp Business number. send(sale) returns true when it has taken the
 * tap over, false when the caller should open wa.me as it always did:
 * no number connected, an unsynced offline bill, a bill with no customer
 * phone, or a bill whose API send already failed once.
 */
export function useInvoiceWhatsapp() {
    const page = usePage();
    const { t } = useI18n();
    const { toast } = useToast();
    const failed = new Set();
    let sending = false;

    async function post(sale) {
        sending = true;
        toast(t('pos.whatsappSending'));
        try {
            const res = await fetchWithSessionRetry(route('app.sales.whatsapp', sale.id), {
                method: 'POST',
                headers: { 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content, Accept: 'application/json' },
            });
            const data = await res.json().catch(() => ({}));
            if (res.ok && data.ok) {
                toast(t('pos.whatsappSent'));
            } else if (res.status === 429 && data.message) {
                toast(data.message);
            } else {
                failed.add(sale.id);
                toast(t('pos.whatsappApiFailed') + (data.message ? ` (${data.message})` : ''));
            }
        } catch {
            failed.add(sale.id);
            toast(t('pos.whatsappApiFailed'));
        } finally {
            sending = false;
        }
    }

    function send(sale) {
        if (!page.props.whatsappInvoiceApi || !sale?.id || sale.isOfflinePending || !sale.customer?.phone || failed.has(sale.id)) return false;
        if (!sending) post(sale);
        return true;
    }

    return { send };
}
