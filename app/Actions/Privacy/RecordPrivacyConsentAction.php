<?php

namespace App\Actions\Privacy;

use App\Models\Customer;
use App\Models\LegalPage;
use App\Models\PrivacyConsent;
use App\Models\WhatsappMessage;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;

/**
 * Guarda la evidencia de la respuesta del cliente a la autorización de datos.
 *
 * Por WhatsApp no existe IP del cliente (Meta no la entrega); la prueba es el
 * mensaje firmado por Meta: su id (wamid), la hora que reporta WhatsApp, el
 * número o BSUID del remitente y el texto exacto que se le mostró y respondió.
 */
class RecordPrivacyConsentAction
{
    public function execute(
        Customer $customer,
        string $decision,
        ?WhatsappMessage $inbound,
        ?string $promptText,
        ?string $ipAddress = null,
        ?string $userAgent = null,
        string $channel = 'whatsapp',
    ): PrivacyConsent {
        $policy = LegalPage::findPublished(LegalPage::PRIVACY);
        $payload = $inbound?->payload_json ?? [];
        $timestamp = Arr::get($payload, 'timestamp');

        return PrivacyConsent::query()->create([
            'customer_id' => $customer->id,
            'decision' => $decision,
            'channel' => $channel,
            'whatsapp_message_id' => $inbound?->id,
            'provider_message_id' => $inbound?->provider_message_id,
            'response_text' => $inbound?->body_text,
            'prompt_text' => $promptText,
            'policy_url' => $policy?->publicUrl() ?? url('/'.LegalPage::PRIVACY),
            'policy_version' => $policy !== null ? hash('sha256', (string) $policy->body) : null,
            'policy_updated_at' => $policy?->updated_at,
            'wa_phone' => $customer->phone,
            'wa_user_id' => $customer->wa_user_id,
            'wa_username' => $customer->wa_username,
            'wa_profile_name' => $customer->name,
            'provider_timestamp' => is_numeric($timestamp) ? Carbon::createFromTimestamp((int) $timestamp, config('app.timezone')) : null,
            // Solo llegan al bot los webhooks con firma de Meta válida.
            'signature_verified' => $inbound !== null && $channel === 'whatsapp',
            'ip_address' => $ipAddress,
            'user_agent' => $userAgent,
            'recorded_at' => now(),
        ]);
    }
}
