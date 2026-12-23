<?php

namespace App\Actions\WhatsApp;

use App\Models\Payment;
use App\Models\WhatsappMessage;
use Illuminate\Support\Str;

/**
 * Avisa al cliente que su comprobante no fue aprobado, con el motivo escrito
 * en el panel, para que pueda enviar otro antes de perder sus números.
 */
class SendPaymentRejectedWhatsappNotificationAction
{
    /** Largo máximo del motivo: el mismo del campo del panel. */
    public const REASON_MAX_LENGTH = 500;

    private const BODY = "Hola {customer_name}, revisamos tu comprobante para la rifa {raffle_title} y *no pudimos verificar el pago*.\n\n*Motivo:* {reason}\n\nEnvía una *foto o PDF* del nuevo comprobante por este chat lo antes posible para conservar tus números.";

    private const BODY_DRAW_STARTED = "Hola {customer_name}, revisamos tu comprobante para la rifa {raffle_title} y *no pudimos verificar el pago*.\n\n*Motivo:* {reason}\n\nEl sorteo *ya comenzó*, así que no podemos recibir otro comprobante para esta rifa. Si tienes dudas, escribe *ASESOR*.";

    public function __construct(
        protected QueueOperationalCampaignWhatsappAction $queueOperationalCampaignWhatsappAction,
    ) {}

    public function execute(Payment $payment): ?WhatsappMessage
    {
        $payment->loadMissing(['purchase.customer', 'purchase.raffle']);
        $purchase = $payment->purchase;

        if ($purchase?->customer === null || $payment->status !== 'rejected') {
            return null;
        }

        $drawStarted = (bool) $purchase->raffle?->hasDrawStarted();

        return $this->queueOperationalCampaignWhatsappAction->execute(
            customer: $purchase->customer,
            intent: $drawStarted ? 'payment_rejected_draw_started' : 'payment_rejected',
            variables: [
                'customer_name' => $purchase->customer->name ?: 'cliente',
                'raffle_title' => $purchase->raffle_title_snapshot ?: $purchase->raffle?->title ?: 'tu rifa',
                // Las plantillas de Meta no aceptan saltos de línea en las variables.
                'reason' => Str::limit(Str::squish((string) $payment->rejection_reason), self::REASON_MAX_LENGTH),
            ],
            context: ['purchase_id' => $purchase->id, 'payment_id' => $payment->id],
            fallback: $drawStarted ? self::BODY_DRAW_STARTED : self::BODY,
        );
    }
}
