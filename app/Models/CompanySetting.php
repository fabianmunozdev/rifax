<?php

namespace App\Models;

use Illuminate\Support\Facades\Storage;
use App\Models\Concerns\DeletesReplacedUploadedFiles;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class CompanySetting extends Model
{
    use DeletesReplacedUploadedFiles;
    use HasFactory;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'trade_name',
        'legal_name',
        'tax_id',
        'whatsapp_bot_phone',
        'support_phone',
        'payment_notification_phone',
        'support_email',
        'website_url',
        'logo_path',
        'primary_color',
        'secondary_color',
        'accent_color',
        'timezone',
        'currency_code',
        'default_locale',
        'help_message',
        'terms_url',
        'privacy_policy_url',
    ];

    /**
     * @return list<string>
     */
    public function managedUploadedFileAttributes(): array
    {
        return ['logo_path'];
    }

    /**
     * A dónde llegan los avisos de comprobantes. Null si no hay número o si es el
     * del bot: WhatsApp no permite que un número se escriba a sí mismo.
     */
    public function paymentNotificationPhone(): ?string
    {
        $phone = $this->payment_notification_phone ?: $this->support_phone;

        return blank($phone) || self::samePhone($phone, $this->whatsapp_bot_phone) ? null : $phone;
    }

    /**
     * Compara sin importar espacios, el signo + ni el indicativo del país.
     */
    public static function samePhone(?string $first, ?string $second): bool
    {
        [$a, $b] = array_map(fn (?string $phone): string => substr((string) preg_replace('/\D+/', '', (string) $phone), -10), [$first, $second]);

        return $a !== '' && $a === $b;
    }

    /**
     * El logo incrustado, para que la imagen del boleto no dependa de descargarlo.
     */
    public function logoDataUri(): ?string
    {
        $disk = Storage::disk('public');

        if (blank($this->logo_path) || ! $disk->exists($this->logo_path)) {
            return null;
        }

        $mime = str_ends_with(strtolower($this->logo_path), '.svg')
            ? 'image/svg+xml'
            : ($disk->mimeType($this->logo_path) ?: 'image/png');

        return 'data:'.$mime.';base64,'.base64_encode((string) $disk->get($this->logo_path));
    }
}
