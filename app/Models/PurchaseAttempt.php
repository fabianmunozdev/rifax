<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Cada vez que un cliente empieza a comprar, y hasta qué paso llegó.
 */
class PurchaseAttempt extends Model
{
    public const OPEN = 'open';

    public const COMPLETED = 'completed';

    public const ABANDONED = 'abandoned';

    /** Cambió sus números por otros: sigue comprando en otro intento. */
    public const REPLACED = 'replaced';

    /** Minutos sin avanzar para contar como abandono. */
    public const IDLE_MINUTES = 60;

    public const STEPS = [
        'raffle' => 'Elegir la rifa',
        'quantity' => 'Elegir la cantidad',
        'mode' => 'Elegir o aleatorio',
        'numbers' => 'Escoger los números',
        'payment' => 'Enviar el pago',
        'rejected' => 'Pago rechazado sin corregir',
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'customer_id', 'raffle_id', 'purchase_id', 'raffle_title', 'status', 'last_step', 'quantity', 'last_activity_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'last_activity_at' => 'datetime',
        ];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function raffle(): BelongsTo
    {
        return $this->belongsTo(Raffle::class);
    }

    public function purchase(): BelongsTo
    {
        return $this->belongsTo(Purchase::class);
    }

    /**
     * Con números apartados decide el vencimiento de la reserva; antes de eso, el tiempo sin avanzar.
     */
    public function scopeAbandoned(Builder $query): Builder
    {
        return $query->where(fn (Builder $query): Builder => $query
            ->where('purchase_attempts.status', self::ABANDONED)
            ->orWhere(fn (Builder $query): Builder => $query
                ->where('purchase_attempts.status', self::OPEN)
                ->whereNull('purchase_attempts.purchase_id')
                ->where('purchase_attempts.last_activity_at', '<', now()->subMinutes(self::IDLE_MINUTES))));
    }

    /**
     * Añade `bought_later`: si después envió el comprobante de otra compra de la misma rifa.
     */
    public function scopeWithBoughtLater(Builder $query): Builder
    {
        return $query->withExists(['customer as bought_later' => fn (Builder $query): Builder => self::boughtLater($query)]);
    }

    public static function boughtLater(Builder $customers): Builder
    {
        return $customers->whereHas('purchases', fn (Builder $query): Builder => $query
            ->whereIn('purchases.status', ['payment_submitted', 'paid'])
            ->whereColumn('purchases.created_at', '>=', 'purchase_attempts.created_at')
            ->where(fn (Builder $query): Builder => $query
                ->whereNull('purchase_attempts.raffle_id')
                ->orWhereColumn('purchases.raffle_id', 'purchase_attempts.raffle_id')));
    }
}
