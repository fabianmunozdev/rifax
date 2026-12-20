<?php

namespace App\Actions\Purchases;

use App\Models\ConversationState;
use App\Models\Purchase;
use App\Models\PurchaseAttempt;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Anota en qué paso va cada compra. Es información para consultas: si falla,
 * se reporta y la compra del cliente sigue igual.
 */
class TrackPurchaseAttemptAction
{
    private const STEP_BY_CONVERSATION_STATUS = [
        'purchase_select_raffle' => 'raffle',
        'purchase_enter_quantity' => 'quantity',
        'purchase_choose_mode' => 'mode',
        'purchase_select_numbers' => 'numbers',
    ];

    /**
     * Pasos antes de apartar los números. Desde la reserva los anota fromPurchase().
     */
    public function fromConversation(ConversationState $state): void
    {
        $step = self::STEP_BY_CONVERSATION_STATUS[$state->status] ?? null;

        if ($step === null) {
            return;
        }

        $this->safely(function () use ($state, $step): void {
            $attempt = $this->openAttempt($state->customer_id) ?? new PurchaseAttempt([
                'customer_id' => $state->customer_id,
                'status' => PurchaseAttempt::OPEN,
            ]);

            $attempt->fill([
                'raffle_id' => $state->current_raffle_id,
                'raffle_title' => $state->currentRaffle()->value('title'),
                'last_step' => $step,
                'quantity' => $state->requested_quantity,
                'last_activity_at' => now(),
            ])->save();
        });
    }

    /**
     * Se llama al crear la compra y cada vez que cambia de estado, venga del chat, la web o el panel.
     */
    public function fromPurchase(Purchase $purchase): void
    {
        $this->safely(function () use ($purchase): void {
            $attempt = PurchaseAttempt::query()->where('purchase_id', $purchase->id)->first();

            if ($attempt === null && $purchase->status !== 'reserved') {
                return; // Compras anteriores a este registro.
            }

            $attempt ??= $this->openAttempt($purchase->customer_id) ?? new PurchaseAttempt(['customer_id' => $purchase->customer_id]);

            $attempt->fill([
                'purchase_id' => $purchase->id,
                'raffle_id' => $purchase->raffle_id,
                'raffle_title' => $purchase->raffle_title_snapshot,
                'quantity' => $purchase->quantity,
                'last_activity_at' => now(),
                'status' => match ($purchase->status) {
                    'payment_submitted', 'paid' => PurchaseAttempt::COMPLETED,
                    'cancelled' => isset($purchase->metadata_json['replaced_by_new_reservation_at'])
                        ? PurchaseAttempt::REPLACED
                        : PurchaseAttempt::ABANDONED,
                    'expired' => PurchaseAttempt::ABANDONED,
                    default => PurchaseAttempt::OPEN,
                },
                'last_step' => match ($purchase->status) {
                    'reserved' => 'payment',
                    'rejected' => 'rejected',
                    default => $attempt->last_step ?? 'payment',
                },
            ]);

            // Al vencer, la última actividad es la del cliente, no la hora en que corrió la tarea.
            if ($purchase->status === 'expired' && $attempt->exists) {
                $attempt->last_activity_at = $attempt->getOriginal('last_activity_at');
            }

            $attempt->save();
        });
    }

    protected function openAttempt(int $customerId): ?PurchaseAttempt
    {
        return PurchaseAttempt::query()
            ->where('customer_id', $customerId)
            ->where('status', PurchaseAttempt::OPEN)
            ->whereNull('purchase_id')
            ->where('last_activity_at', '>=', now()->subMinutes(PurchaseAttempt::IDLE_MINUTES))
            ->latest('id')
            ->first();
    }

    protected function safely(callable $callback): void
    {
        try {
            // Con su propio punto de guardado: un error aquí no deshace la compra.
            DB::transaction($callback);
        } catch (Throwable $e) {
            report($e);
        }
    }
}
