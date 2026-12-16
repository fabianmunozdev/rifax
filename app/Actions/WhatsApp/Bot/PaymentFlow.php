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
    public function __construct(
        protected BotKeywords $botKeywords,
        protected BotMessages $botMessages,
        protected BotRaffles $botRaffles,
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

                return $this->purchaseFlow->handleExpiredState($customer, $state, '');
            }

            if ($state->status === 'purchase_rejected') {
                $reminder = $purchase !== null
                    ? $this->botMessages->renderPaymentWaitingReminder($purchase)
                    : 'Envía una foto o PDF del nuevo comprobante para continuar.';

                return 'Tu pago fue rechazado. Envía una foto o PDF del nuevo comprobante para continuar.'.PHP_EOL.PHP_EOL.$reminder;
            }

            if ($purchase === null) {
                return 'No encontramos una compra activa. Si deseas iniciar una nueva, escribe COMPRAR o MENU.';
            }

            return $this->botMessages->renderPaymentWaitingReminder($purchase);
        }

        if ($purchase === null) {
            return 'No encontramos una compra activa para asociar este comprobante. Si lo deseas, escribe COMPRAR para iniciar una nueva o MENU para volver al inicio.';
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
                str_contains($e->getMessage(), 'already submitted') => 'Ya tienes un comprobante en revisión. Si deseas reemplazarlo, escribe REEMPLAZAR y luego envía el nuevo comprobante.',
                str_contains($e->getMessage(), 'draw time') => 'El sorteo de esta rifa ya comenzó, así que ya no podemos recibir comprobantes para ella. Si necesitas ayuda, escribe ASESOR.',
                default => 'No pudimos registrar tu comprobante para esta compra. Escribe ASESOR y te ayudamos personalmente.',
            };

            return $message;
        }

        return 'Hemos recibido tu comprobante y tu compra está en revisión.'.PHP_EOL.PHP_EOL.'Te avisaremos por este medio cuando el pago sea aprobado o rechazado.'.PHP_EOL.PHP_EOL.'Si necesitas reemplazar el comprobante antes de la revisión, escribe REEMPLAZAR y envía el nuevo comprobante.';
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

            return WhatsAppReply::prefixed('Tu compra ya no está en revisión. Regresamos al menú principal.'.PHP_EOL.PHP_EOL, $this->botMessages->renderMainMenu());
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
                    );
                } catch (InvalidArgumentException $e) {
                    return 'No pudimos reemplazar tu comprobante. Escribe ASESOR y te ayudamos personalmente, o MENU para ver las opciones.';
                }

                return 'Hemos reemplazado tu comprobante y la compra sigue en revisión. Te avisaremos cuando tengamos una respuesta.';
            }

            if ($this->botKeywords->isReplaceCommand($normText)) {
                $state->forceFill([
                    'metadata_json' => array_merge($state->metadata_json ?? [], [
                        'awaiting_replacement_proof' => true,
                        'replacement_for_payment_id' => $pendingPayment?->id,
                    ]),
                ])->save();

                return 'Listo. Envía la nueva foto o PDF del comprobante en el siguiente mensaje para reemplazar el comprobante actual.';
            }

            if (self::isProofMedia($inboundMessage)) {
                return 'Recibimos una imagen. Para reemplazar tu comprobante actual primero escribe REEMPLAZAR y luego envía el nuevo comprobante.';
            }
        }

        $info = 'Tu compra sigue en revisión. Te avisaremos por este medio cuando tengamos una respuesta.';
        $buttons = [];

        if ($pendingPayment !== null) {
            $info .= PHP_EOL.PHP_EOL
                .'Si necesitas reemplazar el comprobante antes de nuestra revisión, escribe REEMPLAZAR y luego envía el nuevo comprobante.';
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
