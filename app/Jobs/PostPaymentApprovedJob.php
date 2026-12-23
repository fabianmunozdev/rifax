<?php

namespace App\Jobs;

use App\Actions\Tickets\GenerateTicketForPurchaseAction;
use App\Actions\Tickets\RegenerateTicketAssetsAction;
use App\Actions\WhatsApp\Bot\OnboardingFlow;
use App\Actions\WhatsApp\SendPurchasePaidWhatsappNotificationAction;
use App\Models\ConversationState;
use App\Models\Purchase;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

class PostPaymentApprovedJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /**
     * @var array<int,int>
     */
    public array $backoff = [30, 90, 240];

    /**
     * @param  bool  $refreshTicket  el cliente acaba de dar sus datos: el boleto se vuelve a generar con ellos
     */
    public function __construct(public int $purchaseId, public bool $refreshTicket = false)
    {
        $this->afterCommit();
    }

    public function handle(
        GenerateTicketForPurchaseAction $generateTicketForPurchaseAction,
        SendPurchasePaidWhatsappNotificationAction $sendPurchasePaidWhatsappNotificationAction,
        OnboardingFlow $onboardingFlow,
        RegenerateTicketAssetsAction $regenerateTicketAssetsAction,
    ): void {
        /** @var Purchase|null $purchase */
        $purchase = Purchase::query()
            ->with(['customer', 'raffle', 'ticket', 'numbers', 'conversationStates'])
            ->find($this->purchaseId);

        if ($purchase === null) {
            Log::warning('PostPaymentApprovedJob: purchase not found, aborting.', [
                'purchase_id' => $this->purchaseId,
            ]);

            return;
        }

        if ($purchase->status !== 'paid') {
            Log::warning('PostPaymentApprovedJob: purchase status is not paid, aborting.', [
                'purchase_id' => $purchase->id,
                'status' => $purchase->status,
            ]);

            return;
        }

        try {
            $ticket = $generateTicketForPurchaseAction->execute($purchase);

            if ($this->refreshTicket) {
                $regenerateTicketAssetsAction->execute($ticket->fresh());
            }
        } catch (\Throwable $e) {
            Log::error('PostPaymentApprovedJob: GenerateTicketForPurchaseAction failed.', [
                'purchase_id' => $purchase->id,
                'ticket_id' => $purchase->ticket?->id,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
        }

        $purchaseWithTicket = $purchase->fresh(['customer', 'raffle', 'ticket', 'numbers', 'conversationStates']) ?? $purchase;

        if ($this->askForMissingData($purchaseWithTicket, $onboardingFlow, $sendPurchasePaidWhatsappNotificationAction)) {
            return;
        }

        // Sin la imagen: el cliente ve su boleto con el botón "Ver boleto".
        try {
            $sendPurchasePaidWhatsappNotificationAction->execute($purchaseWithTicket);
        } catch (\Throwable $e) {
            Log::error('PostPaymentApprovedJob: SendPurchasePaidWhatsappNotificationAction failed.', [
                'purchase_id' => $purchaseWithTicket->id,
                'ticket_id' => $purchaseWithTicket->ticket?->id,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
        }
    }

    /**
     * El boleto lleva el nombre completo. Si falta y se le puede escribir, se pide y el boleto
     * sale cuando responda. Fuera de las 24 horas sale la plantilla, y "Ver boleto" lo pide.
     */
    protected function askForMissingData(
        Purchase $purchase,
        OnboardingFlow $onboardingFlow,
        SendPurchasePaidWhatsappNotificationAction $notification,
    ): bool {
        $state = ConversationState::query()
            ->where('customer_id', $purchase->customer_id)
            ->where('channel', 'whatsapp')
            ->first();

        if ($purchase->customer === null
            || $state === null
            || ! $state->isWithinCustomerServiceWindow()
            || $state->isHandledByHuman()
            || $onboardingFlow->hasDeclined($purchase->customer)) {
            return false;
        }

        $prompt = $onboardingFlow->askForPurchaseData($purchase->customer, $state, $purchase);

        if ($prompt === null) {
            return false;
        }

        $notification->askForData($purchase, $prompt);

        return true;
    }
}
