<?php

namespace App\Support;

use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Thin wrapper over Meta's WhatsApp Cloud API (graph.facebook.com) — each
 * shop brings its own Phone Number ID + permanent access token from their
 * own Meta Business account (see WhatsappCredential), same
 * bring-your-own-key shape as the payment gateway drivers.
 *
 * IMPORTANT, not optional: WhatsApp only allows free-form text messages to
 * a customer within a 24-hour window after that customer last messaged the
 * business — true bulk/marketing sends to a customer list outside that
 * window MUST use a pre-approved message template (created and approved in
 * Meta Business Manager first). Sending free text to someone outside the
 * window will be rejected by Meta with error code 131047. This class
 * supports both call shapes; the caller (WhatsappBulkController) is
 * responsible for picking the right one and explaining the constraint to
 * the shop owner in the UI, not silently failing.
 *
 * NOTE: written without a live Meta Business account to test end-to-end
 * against — the field names/response shape match Meta's (v23.0)
 * documented Cloud API, but should be re-verified against a real sandbox
 * before a shop's first live send.
 */
class WhatsappCloudApi
{
    private const API_VERSION = 'v23.0';

    /** @return array{ok: bool, message_id: ?string, error: ?string} */
    public function sendTemplate(array $credentials, string $toPhone, string $templateName, string $languageCode = 'bn', array $bodyParams = []): array
    {
        return $this->send($credentials, $this->templatePayload($toPhone, $templateName, $languageCode, $bodyParams));
    }

    public function templatePayload(string $toPhone, string $templateName, string $languageCode = 'bn', array $bodyParams = []): array
    {
        $components = [];
        if (! empty($bodyParams)) {
            $components[] = [
                'type' => 'body',
                'parameters' => array_map(fn ($p) => ['type' => 'text', 'text' => (string) $p], $bodyParams),
            ];
        }

        return [
            'messaging_product' => 'whatsapp',
            'to' => $this->normalizePhone($toPhone),
            'type' => 'template',
            'template' => [
                'name' => $templateName,
                'language' => ['code' => $languageCode],
                ...($components ? ['components' => $components] : []),
            ],
        ];
    }

    /** Only actually delivers within Meta's 24-hour customer-service window — see class docblock. */
    public function sendText(array $credentials, string $toPhone, string $body): array
    {
        return $this->send($credentials, $this->textPayload($toPhone, $body));
    }

    public function textPayload(string $toPhone, string $body): array
    {
        return [
            'messaging_product' => 'whatsapp',
            'to' => $this->normalizePhone($toPhone),
            'type' => 'text',
            'text' => ['body' => $body],
        ];
    }

    /**
     * Same 24-hour window constraint as sendText(). $imageUrl must be a
     * publicly reachable URL (Meta fetches it server-side) — the caller
     * uploads the image to this app's own public disk first and passes
     * that URL, rather than this class handling Meta's separate resumable
     * media-upload endpoint, which a simple link-based image message
     * doesn't need.
     */
    public function sendImage(array $credentials, string $toPhone, string $imageUrl, string $caption = ''): array
    {
        return $this->send($credentials, $this->imagePayload($toPhone, $imageUrl, $caption));
    }

    public function imagePayload(string $toPhone, string $imageUrl, string $caption = ''): array
    {
        return [
            'messaging_product' => 'whatsapp',
            'to' => $this->normalizePhone($toPhone),
            'type' => 'image',
            'image' => ['link' => $imageUrl, ...($caption !== '' ? ['caption' => $caption] : [])],
        ];
    }

    /**
     * Sends several payloads at once. One request after another would take
     * minutes for a list of a few hundred customers and the web request
     * would be cut off halfway.
     *
     * @param  list<array>  $payloads
     * @return array{sent: int, failed: int}
     */
    public function sendMany(array $credentials, array $payloads): array
    {
        $phoneNumberId = $credentials['phone_number_id'] ?? null;
        $accessToken = $credentials['access_token'] ?? null;
        if (! $phoneNumberId || ! $accessToken) {
            return ['sent' => 0, 'failed' => count($payloads)];
        }

        $responses = Http::pool(fn (Pool $pool) => array_map(
            fn (array $payload) => $pool->withToken($accessToken)->timeout(15)->post($this->url($phoneNumberId), $payload),
            $payloads,
        ));

        $sent = 0;
        foreach ($responses as $response) {
            if ($response instanceof Response && $response->successful()) {
                $sent++;
            } else {
                Log::warning('WhatsApp Cloud API send failed', $response instanceof Response
                    ? ['status' => $response->status(), 'body' => $response->json()]
                    : ['error' => $response instanceof \Throwable ? $response->getMessage() : 'no response']);
            }
        }

        return ['sent' => $sent, 'failed' => count($payloads) - $sent];
    }

    private function url(string $phoneNumberId): string
    {
        return rtrim(config('services.whatsapp.base_url'), '/').'/'.self::API_VERSION."/{$phoneNumberId}/messages";
    }

    private function send(array $credentials, array $payload): array
    {
        $phoneNumberId = $credentials['phone_number_id'] ?? null;
        $accessToken = $credentials['access_token'] ?? null;
        if (! $phoneNumberId || ! $accessToken) {
            return ['ok' => false, 'message_id' => null, 'error' => 'phone_number_id/access_token missing'];
        }

        try {
            $response = Http::withToken($accessToken)
                ->timeout(15)
                ->post($this->url($phoneNumberId), $payload);
        } catch (\Throwable $e) {
            Log::warning('WhatsApp Cloud API request failed', ['error' => $e->getMessage()]);

            return ['ok' => false, 'message_id' => null, 'error' => $e->getMessage()];
        }

        if ($response->failed()) {
            $error = $response->json('error.message') ?? 'unknown error';
            Log::warning('WhatsApp Cloud API send failed', ['status' => $response->status(), 'body' => $response->json()]);

            return ['ok' => false, 'message_id' => null, 'error' => $error];
        }

        return ['ok' => true, 'message_id' => $response->json('messages.0.id'), 'error' => null];
    }

    /** Meta wants a plain international-format number, no leading +, no spaces/dashes — best-effort BD-number normalization (assumes a bare 01XXXXXXXXX means Bangladesh). */
    private function normalizePhone(string $phone): string
    {
        $digits = preg_replace('/\D/', '', $phone);
        if (str_starts_with($digits, '01') && strlen($digits) === 11) {
            return '88'.$digits;
        }

        return $digits;
    }
}
