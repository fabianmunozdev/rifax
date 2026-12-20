<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Cliente que pidió el descuento para la próxima rifa. Por ahora solo se
 * guardan los datos: ninguna compra lo aplica todavía.
 */
class RaffleInterest extends Model
{
    public const DISCOUNT_PERCENT = 20;

    /**
     * @var list<string>
     */
    protected $fillable = ['customer_id', 'raffle_id', 'raffle_title', 'name', 'phone', 'discount_percent'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['discount_percent' => 'integer'];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function raffle(): BelongsTo
    {
        return $this->belongsTo(Raffle::class);
    }
}
