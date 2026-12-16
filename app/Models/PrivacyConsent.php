<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * Evidencia de una respuesta del cliente a la autorización de tratamiento de datos.
 * Es un registro de solo escritura: no se actualiza ni se elimina.
 */
class PrivacyConsent extends Model
{
    public const DECISION_ACCEPTED = 'accepted';

    public const DECISION_REJECTED = 'rejected';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'policy_updated_at' => 'datetime',
            'provider_timestamp' => 'datetime',
            'recorded_at' => 'datetime',
            'signature_verified' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('La evidencia de consentimiento no se puede modificar.'));
        static::deleting(fn () => throw new LogicException('La evidencia de consentimiento no se puede eliminar.'));
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function whatsappMessage(): BelongsTo
    {
        return $this->belongsTo(WhatsappMessage::class);
    }
}
