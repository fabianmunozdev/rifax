<?php

namespace App\Actions\WhatsApp\Bot;

use App\Actions\Payments\SubmitPaymentProofAction;
use App\Models\PaymentProof;
use App\Models\ConversationState;
use App\Models\Customer;
use App\Models\Purchase;
use App\Models\WhatsappMessage;
use App\Support\WhatsAppReply;
use InvalidArgumentException;

/**
 * Recepción de comprobantes de pago y compras en revisión.
 */
class PaymentFlow
{
    private const STATES_WITHOUT_PENDING_PAYMENT = [
        'main_menu', 'info_help', 'purchase_paid', 'purchase_expired',
        'purchase_select_raffle', 'purchase_enter_quantity', 'purchase_choose_mode', 'purchase_select_numbers',
    ];

    public function __construct(
        protected BotKeywords $botKeywords,
        protected BotMessages $botMessages,
        protected BotRaffles $botRaffles,
        protected OnboardingFlow $onboardingFlow,
        protected PurchaseFlow $purchaseFlow,
        protected SubmitPaymentProofAction $submitPaymentProofAction,
    ) {}

    public function handlePaymentProofStep(Customer $customer, ConversationState $state, WhatsappMessage $inboundMessage): WhatsAppReply|string
    {
        $purchase = $state->purchase;

        if ($purchase === null) {
            $purchase = Purchase::query()
                ->where('customer_id', $customer->id)
                ->whereIn('status', ['reserved', 'rejected'])
                ->latest('id')
                ->first();
        }

        if (! self::isProofMedia($inboundMessage)) {
            if ($purchase !== null && $purchase->status === 'expired') {
                $state->forceFill([
                    'status' => 'purchase_expired',
                    'context_expires_at' => now(),
                ])->save();

                return $this->purchaseFlow->handleExpiredState($state, '');
            }

            if ($state->status === 'purchase_rejected') {
                return $this->botMessages->renderPaymentWaitingReminder(
                    $purchase,
                    'Lo siento, *no pude verificar tu pago*. Envía una *foto o PDF* del nuevo comprobante para continuar.',
                );
            }

            if ($purchase === null) {
                return 'No encontramos una compra activa. Si deseas iniciar una nueva, escribe *COMPRAR* o *MENU*.';
            }

            return $this->botMessages->renderPaymentWaitingReminder($purchase);
        }

        if ($purchase === null) {
            return 'No encontramos una compra activa para asociar este comprobante. Si lo deseas, escribe *COMPRAR* para iniciar una nueva o *MENU* para volver al inicio.';
        }

        try {
            $this->submitPaymentProofAction->execute(
                purchase: $purchase,
                whatsappMessage: $inboundMessage,
                storagePath: PaymentProof::newStoragePath($inboundMessage->id),
                originalFilename: self::proofFilename($inboundMessage),
                mimeType: self::proofMimeType($inboundMessage),
                metadata: ['replace_previous' => false],
            );
        } catch (InvalidArgumentException $e) {
            $message = match (true) {
                str_contains($e->getMessage(), 'already submitted') => 'Ya tienes un comprobante *en revisión*. Si deseas reemplazarlo, escribe *REEMPLAZAR* y luego envía el nuevo comprobante.',
                str_contains($e->getMessage(), 'draw time') => 'El sorteo de esta rifa *ya comenzó*, así que ya no podemos recibir comprobantes para ella. Si necesitas ayuda, escribe *ASESOR*.',
                default => 'No pudimos registrar tu comprobante para esta compra. Escribe *ASESOR* y te ayudamos personalmente.',
            };

            return $message;
        }

        $this->setUnderReview($state, $purchase);

        // El comprobante ya está a salvo; ahora sí se piden los datos para el boleto, solo si faltan.
        $dataPrompt = $this->onboardingFlow->askForPurchaseData($customer, $state, $purchase);

        return $this->botMessages->renderProofReceived().PHP_EOL.PHP_EOL
            .($dataPrompt ?? $this->botMessages->renderReplaceHint());
    }

    /**
     * El estado lo cambia SubmitPaymentProofAction en la base; aquí se refleja en el objeto en uso.
     */
    protected function setUnderReview(ConversationState $state, Purchase $purchase): void
    {
        $state->refresh();
        $state->setRelation('purchase', $purchase->refresh());
    }

    /**
     * Si el cliente volvió al menú (o empezó otra compra), la conversación ya no
     * apunta a su compra pendiente. Al enviar el comprobante, o pedir cambiarlo,
     * se retoma la más reciente para que no pierda sus números.
     */
    public function resumePendingPurchase(Customer $customer, ConversationState $state, WhatsappMessage $inboundMessage, string $normText): void
    {
        $sendsProof = self::isProofMedia($inboundMessage);

        // Mientras se le piden los datos puede mandar otra foto o escribir REEMPLAZAR: primero se atiende el comprobante.
        if (($sendsProof || $this->botKeywords->isReplaceCommand($normText)) && OnboardingFlow::isCollecting($state)) {
            $this->onboardingFlow->restorePurchaseState($state);
        }

        if ((! $sendsProof && ! $this->botKeywords->isReplaceCommand($normText))
            || ! in_array($state->status, self::STATES_WITHOUT_PENDING_PAYMENT, true)) {
            return;
        }

        $purchase = Purchase::query()
            ->where('customer_id', $customer->id)
            // Una foto suelta no cambia un comprobante en revisión: para eso debe escribir REEMPLAZAR.
            ->whereIn('status', $sendsProof ? ['reserved', 'rejected'] : ['reserved', 'rejected', 'payment_submitted'])
            ->latest('id')
            ->first();

        if ($purchase === null) {
            return;
        }

        $state->forceFill([
            'status' => match ($purchase->status) {
                'rejected' => 'purchase_rejected',
                'payment_submitted' => 'purchase_under_review',
                default => 'purchase_payment_instructions',
            },
            'purchase_id' => $purchase->id,
            'reservation_id' => $purchase->reservation_id,
            'current_raffle_id' => $purchase->raffle_id,
        ])->save();
        $state->setRelation('purchase', $purchase);
    }

    public function handlePurchaseUnderReview(Customer $customer, ConversationState $state, WhatsappMessage $inboundMessage, string $normText): WhatsAppReply|string
    {
        $purchase = $state->purchase;

        if ($purchase === null) {
            $purchase = Purchase::query()
                ->where('customer_id', $customer->id)
                ->latest('id')
                ->first();
        }

        if ($purchase === null || ! in_array($purchase->status, ['payment_submitted'], true)) {
            $this->botRaffles->resetToMainMenu($state);

            return $this->botMessages->renderWelcome('Tu compra ya no está en revisión. ¿Qué quieres hacer?');
        }

        $pendingPayment = $purchase->payments()
            ->where('status', 'pending_review')
            ->latest('id')
            ->first();

        if ($this->botKeywords->isReplaceCommand($normText) || self::isProofMedia($inboundMessage)) {
            if ($pendingPayment !== null && self::isProofMedia($inboundMessage)) {
                try {
                    $this->submitPaymentProofAction->execute(
                        purchase: $purchase,
                        whatsappMessage: $inboundMessage,
                        storagePath: PaymentProof::newStoragePath($inboundMessage->id),
                        originalFilename: self::proofFilename($inboundMessage),
                        mimeType: self::proofMimeType($inboundMessage),
                        metadata: ['replace_previous_payment_id' => $pendingPayment->id, 'replace_previous' => true],
                        replacing: $pendingPayment,
                    );
                } catch (InvalidArgumentException $e) {
                    return 'No pudimos reemplazar tu comprobante. Escribe *ASESOR* y te ayudamos personalmente, o *MENU* para ver las opciones.';
                }

                $dataPrompt = $this->onboardingFlow->hasDeclined($customer)
                    ? null
                    : $this->onboardingFlow->askForPurchaseData($customer, $state, $purchase);

                return 'Hemos *reemplazado tu comprobante* y la compra sigue *en revisión*. Te avisaremos cuando tengamos una respuesta.'
                    .($dataPrompt !== null ? PHP_EOL.PHP_EOL.$dataPrompt : '');
            }

            if ($this->botKeywords->isReplaceCommand($normText)) {
                $state->forceFill([
                    'metadata_json' => array_merge($state->metadata_json ?? [], [
                        'awaiting_replacement_proof' => true,
                        'replacement_for_payment_id' => $pendingPayment?->id,
                    ]),
                ])->save();

                return 'Listo. Envía la *nueva foto o PDF* del comprobante en el siguiente mensaje para reemplazar el comprobante actual.';
            }

            if (self::isProofMedia($inboundMessage)) {
                return 'Recibimos una imagen. Para reemplazar tu comprobante actual primero escribe *REEMPLAZAR* y luego envía el nuevo comprobante.';
            }
        }

        $info = 'Tu compra sigue *en revisión*. Te avisaremos por este medio cuando tengamos una respuesta.';
        $buttons = [];

        if ($pendingPayment !== null) {
            $info .= PHP_EOL.PHP_EOL
                .'Si necesitas reemplazar el comprobante antes de nuestra revisión, escribe *REEMPLAZAR* y luego envía el nuevo comprobante.';
            $buttons[] = ['id' => 'under_review_replace', 'title' => 'Reemplazar'];
        } else {
            $info .= PHP_EOL.PHP_EOL.'Próximamente recibirás nuestra respuesta.';
        }

        $buttons[] = ['id' => 'under_review_menu', 'title' => 'Menú'];

        return WhatsAppReply::make($info, $buttons);
    }

    /**
     * Un comprobante puede llegar como foto o como documento (PDF o imagen).
     */
    public static function isProofMedia(WhatsappMessage $message): bool
    {
        if ($message->message_type === 'image') {
            return true;
        }

        if ($message->message_type !== 'document') {
            return false;
        }

        $mime = strtolower((string) data_get($message->payload_json, 'document.mime_type', ''));

        return $mime === 'application/pdf' || str_starts_with($mime, 'image/');
    }

    public static function proofMimeType(WhatsappMessage $message): string
    {
        return $message->message_type === 'document'
            ? strtolower((string) data_get($message->payload_json, 'document.mime_type', 'application/pdf'))
            : 'image/jpeg';
    }

    public static function proofFilename(WhatsappMessage $message): string
    {
        $extension = match (true) {
            self::proofMimeType($message) === 'application/pdf' => 'pdf',
            self::proofMimeType($message) === 'image/png' => 'png',
            default => 'jpg',
        };

        return 'whatsapp-proof-'.$message->id.'.'.$extension;
    }
}
