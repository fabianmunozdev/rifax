<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Model;

class Customer extends Model
{
    use HasFactory;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'phone',
        'name',
        'name_confirmed_at',
        'document_number',
        'wa_id',
        'wa_user_id',
        'wa_username',
        'wa_profile_name',
        'last_interaction_at',
        'accepted_privacy_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'last_interaction_at' => 'datetime',
            'accepted_privacy_at' => 'datetime',
            'name_confirmed_at' => 'datetime',
        ];
    }

    public function setPhoneAttribute(mixed $value): void
    {
        $this->attributes['phone'] = self::normalizePhone($value);
    }

    public function setWaIdAttribute(mixed $value): void
    {
        $digits = (string) preg_replace('/\D+/', '', (string) $value);
        $this->attributes['wa_id'] = $digits === '' ? null : $digits;
    }

    /**
     * BSUID de WhatsApp: código de país, punto y hasta 128 caracteres
     * (ej. "CO.13491208655302741918" o "CO.ENT.118…"). Se guarda tal cual.
     */
    public static function isWhatsappUserId(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[A-Z]{2}\.(ENT\.)?[A-Za-z0-9]{1,128}$/', $value) === 1;
    }

    /**
     * A quién se le envía: el teléfono si lo tenemos; si no, el BSUID.
     */
    public function whatsappRecipient(): ?string
    {
        $digits = (string) preg_replace('/\D+/', '', (string) ($this->wa_id ?: $this->phone));

        if (strlen($digits) >= 7) {
            return $digits;
        }

        return self::isWhatsappUserId($this->wa_user_id) ? $this->wa_user_id : null;
    }

    /**
     * Contacto que se muestra en el boleto: el celular o, si WhatsApp no lo comparte, el nombre de usuario.
     *
     * @return array{contact_label: string, contact: string}
     */
    public function ticketContact(): array
    {
        return blank($this->phone) && filled($this->wa_username)
            ? ['contact_label' => 'Usuario de WhatsApp', 'contact' => '@'.ltrim($this->wa_username, '@')]
            : ['contact_label' => 'Celular', 'contact' => (string) $this->phone];
    }

    public static function normalizePhone(mixed $value): ?string
    {
        $digits = (string) preg_replace('/\D+/', '', (string) $value);
        if ($digits === '') {
            return null;
        }

        return '+'.$digits;
    }

    public function privacyConsents(): HasMany
    {
        return $this->hasMany(PrivacyConsent::class)->latest('recorded_at');
    }

    public function conversationStates(): HasMany
    {
        return $this->hasMany(ConversationState::class);
    }

    public function currentConversationState(): HasOne
    {
        return $this->hasOne(ConversationState::class)
            ->where('channel', 'whatsapp')
            ->latestOfMany();
    }

    public function reservations(): HasMany
    {
        return $this->hasMany(Reservation::class);
    }

    public function purchases(): HasMany
    {
        return $this->hasMany(Purchase::class);
    }

    public function whatsappMessages(): HasMany
    {
        return $this->hasMany(WhatsappMessage::class);
    }

    public function latestWhatsappMessage(): HasOne
    {
        return $this->hasOne(WhatsappMessage::class)->latestOfMany();
    }
}
