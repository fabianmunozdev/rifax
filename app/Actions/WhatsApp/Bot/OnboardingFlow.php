<?php

namespace App\Actions\WhatsApp\Bot;

use App\Actions\Privacy\RecordPrivacyConsentAction;
use App\Jobs\PostPaymentApprovedJob;
use App\Models\ConversationState;
use App\Models\Customer;
use App\Models\PrivacyConsent;
use App\Models\Purchase;
use App\Models\WhatsappMessage;
use App\Support\WhatsAppReply;
use Illuminate\Support\Str;

/**
 * Nombre y cédula del cliente. No frenan la compra: se piden al recibir el
 * comprobante y, si no respondió, al aprobar el pago o al pedir el boleto.
 *
 * Enviar los datos es la autorización de tratamiento: el aviso va en el mismo
 * mensaje que los pide y queda guardado como evidencia.
 */
class OnboardingFlow
{
    public const PENDING_PURCHASE = 'purchase_data';

    public const PENDING_INTEREST = 'raffle_interest';

    public function __construct(
        protected BotKeywords $botKeywords,
        protected BotMessages $botMessages,
        protected BotRaffles $botRaffles,
        protected RecordPrivacyConsentAction $recordPrivacyConsentAction,
    ) {}

    public static function isCollecting(ConversationState $state): bool
    {
        return in_array($state->status, ['onboarding_collect_name', 'onboarding_collect_document'], true)
            && in_array(($state->metadata_json ?? [])['pending_action'] ?? null, [self::PENDING_PURCHASE, self::PENDING_INTEREST], true);
    }

    public function missingDataStatus(Customer $customer): ?string
    {
        // El nombre del boleto debe escribirlo el cliente: el del perfil de WhatsApp no basta.
        if (! filled($customer->name) || $customer->name_confirmed_at === null) {
            return 'onboarding_collect_name';
        }

        return filled($customer->document_number) ? null : 'onboarding_collect_document';
    }

    /**
     * Si ya dijo que no entrega sus datos, no se le insiste al aprobar el pago ni al pedir el boleto.
     */
    public function hasDeclined(Customer $customer): bool
    {
        return $customer->accepted_privacy_at === null
            && PrivacyConsent::query()->where('customer_id', $customer->id)->latest('id')->value('decision') === PrivacyConsent::DECISION_REJECTED;
    }

    /**
     * Pide el primer dato que falte. Devuelve null si ya está completo.
     */
    public function askForPurchaseData(Customer $customer, ConversationState $state, Purchase $purchase): ?string
    {
        $status = $this->missingDataStatus($customer);

        if ($status === null) {
            return null;
        }

        $state->forceFill([
            'status' => $status,
            'purchase_id' => $purchase->id,
            'metadata_json' => array_merge($state->metadata_json ?? [], ['pending_action' => self::PENDING_PURCHASE]),
        ])->save();
        $state->setRelation('purchase', $purchase);

        return $this->prompt($customer, $status);
    }

    public function askForInterestName(Customer $customer, ConversationState $state): ?string
    {
        if (filled($customer->name) && $customer->name_confirmed_at !== null) {
            return null;
        }

        $state->forceFill([
            'status' => 'onboarding_collect_name',
            'metadata_json' => array_merge($state->metadata_json ?? [], ['pending_action' => self::PENDING_INTEREST]),
        ])->save();

        return 'Para registrarte, responde con tu nombre y apellido.'
            .($customer->accepted_privacy_at === null ? PHP_EOL.PHP_EOL.BotMessages::DATA_CONSENT_NOTICE : '');
    }

    /**
     * Devuelve null cuando ya no falta ningún dato y el router debe terminar.
     */
    public function handleCollectName(Customer $customer, ConversationState $state, string $rawText, ?WhatsappMessage $inbound): WhatsAppReply|string|null
    {
        if ($this->isRefusal($rawText)) {
            return $this->handleRefusal($customer, $state, $inbound);
        }

        $name = preg_replace('/^(?:soy|me llamo|mi nombre es|nombre:?)\s+/iu', '', Str::squish($rawText));

        // Nombre y apellido, solo letras: evita guardar "hola" o "ya pagué" como nombre de una sola palabra.
        if (preg_match('/^(?:hola|buen[ao]s?|gracias|ya|listo|quiero|como|cómo|cuando|cuándo|donde|dónde|porque|por|para)\b/iu', $name) === 1
            || preg_match("/^\p{L}[\p{L}\p{M}.'’-]*(?: [\p{L}\p{M}.'’-]+)+$/u", $name) !== 1 || Str::length($name) > 120) {
            return 'Escribe tu nombre y apellido, solo con letras.'
                .($customer->accepted_privacy_at === null ? PHP_EOL.PHP_EOL.BotMessages::DATA_CONSENT_NOTICE : '');
        }

        $this->recordAcceptance($customer, $inbound);
        $customer->forceFill(['name' => $name, 'name_confirmed_at' => now()])->save();

        if ($this->pendingAction($state) === self::PENDING_INTEREST || $this->missingDataStatus($customer) === null) {
            return null;
        }

        $state->forceFill(['status' => 'onboarding_collect_document'])->save();

        return $this->prompt($customer, 'onboarding_collect_document');
    }

    public function handleCollectDocument(Customer $customer, ConversationState $state, string $rawText, ?WhatsappMessage $inbound): WhatsAppReply|string|null
    {
        if ($this->isRefusal($rawText)) {
            return $this->handleRefusal($customer, $state, $inbound);
        }

        $digits = preg_replace('/\D+/', '', $rawText) ?? '';

        if (strlen($digits) < 5 || strlen($digits) > 15) {
            return $this->prompt($customer, 'onboarding_collect_document');
        }

        $this->recordAcceptance($customer, $inbound);
        $customer->forceFill(['document_number' => $digits])->save();

        return null;
    }

    /**
     * Datos completos: la conversación vuelve al punto real de la compra.
     */
    public function finishPurchaseData(Customer $customer, ConversationState $state): WhatsAppReply|string
    {
        $purchase = $state->purchase;
        $this->restorePurchaseState($state);

        if ($purchase?->status === 'paid') {
            PostPaymentApprovedJob::dispatch($purchase->id, refreshTicket: true);

            return 'Gracias, '.$customer->name.'. En un momento recibes tu boleto.';
        }

        if ($purchase?->status === 'payment_submitted') {
            return 'Gracias, '.$customer->name.'. Tu compra está en revisión. Te enviaremos el boleto por este chat.'
                .PHP_EOL.PHP_EOL.$this->botMessages->renderReplaceHint();
        }

        return $this->botMessages->renderWelcome('Gracias, '.$customer->name.'. ¿Qué quieres hacer?');
    }

    public function restorePurchaseState(ConversationState $state): void
    {
        $metadata = $state->metadata_json ?? [];
        unset($metadata['pending_action'], $metadata['pending_picker_token']);

        $state->forceFill([
            'status' => match ($state->purchase?->status) {
                'reserved' => 'purchase_payment_instructions',
                'payment_submitted' => 'purchase_under_review',
                'rejected' => 'purchase_rejected',
                'paid' => 'purchase_paid',
                'expired' => 'purchase_expired',
                default => 'main_menu',
            },
            'metadata_json' => $metadata,
        ])->save();
    }

    public function pendingAction(ConversationState $state): string
    {
        return (string) (($state->metadata_json ?? [])['pending_action'] ?? '');
    }

    protected function prompt(Customer $customer, string $status): string
    {
        $withNotice = $customer->accepted_privacy_at === null;

        return (string) ($status === 'onboarding_collect_name'
            ? $this->botMessages->renderCollectNamePrompt($withNotice)
            : $this->botMessages->renderCollectDocumentPrompt($withNotice));
    }

    protected function isRefusal(string $rawText): bool
    {
        return in_array($this->botKeywords->normalizeKeywordText($rawText), [
            'NO', 'NO ACEPTO', 'NO AUTORIZO', 'NO QUIERO', 'NO GRACIAS', 'NO DESEO', 'RECHAZO',
        ], true);
    }

    protected function handleRefusal(Customer $customer, ConversationState $state, ?WhatsappMessage $inbound): WhatsAppReply
    {
        $this->recordDecision($customer, PrivacyConsent::DECISION_REJECTED, $inbound);

        $isInterest = $this->pendingAction($state) === self::PENDING_INTEREST;
        $purchase = $state->purchase;
        $this->restorePurchaseState($state);

        if ($isInterest) {
            return $this->botMessages->renderWelcome('Entendido, no te registramos. ¿Qué quieres hacer?');
        }

        if ($purchase?->status === 'paid') {
            PostPaymentApprovedJob::dispatch($purchase->id);
        }

        return $this->botMessages->renderWelcome('Entendido, no pediremos más datos. Tu compra sigue igual. Si tienes dudas, escribe ASESOR.');
    }

    protected function recordAcceptance(Customer $customer, ?WhatsappMessage $inbound): void
    {
        if ($customer->accepted_privacy_at !== null) {
            return;
        }

        $this->recordDecision($customer, PrivacyConsent::DECISION_ACCEPTED, $inbound);
        $customer->forceFill(['accepted_privacy_at' => now()])->save();
    }

    /**
     * Evidencia: guarda el texto exacto que se le mostró (el último mensaje del bot) y su respuesta.
     */
    protected function recordDecision(Customer $customer, string $decision, ?WhatsappMessage $inbound): void
    {
        $prompt = WhatsappMessage::query()
            ->where('customer_id', $customer->id)
            ->where('direction', 'outbound')
            ->when($inbound !== null, fn ($query) => $query->where('id', '<', $inbound->id))
            ->where('body_text', 'like', '%'.BotMessages::DATA_CONSENT_NOTICE.'%')
            ->latest('id')
            ->value('body_text');

        $this->recordPrivacyConsentAction->execute($customer, $decision, $inbound, $prompt);
    }
}
