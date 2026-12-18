<?php

namespace App\Models;

use App\Support\BotFlow\BotFlowCatalog;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\URL;

class BotFlowBoard extends Model
{
    public const DRAFT = 'draft';

    public const SUBMITTED = 'submitted';

    /** Días que dura el enlace que se comparte con el cliente. */
    public const LINK_DAYS = 60;

    protected $fillable = ['status', 'version', 'author_name', 'note', 'base_json', 'board_json', 'submitted_at'];

    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'base_json' => 'array',
            'board_json' => 'array',
            'submitted_at' => 'datetime',
        ];
    }

    /**
     * El borrador compartido. Si no existe, o nadie lo ha tocado, parte de los textos actuales del bot.
     */
    public static function draft(): self
    {
        $draft = static::query()->where('status', self::DRAFT)->latest('id')->first();

        if ($draft !== null && $draft->version > 1) {
            return $draft;
        }

        $current = app(BotFlowCatalog::class)->flows();

        if ($draft === null) {
            return static::query()->create([
                'status' => self::DRAFT,
                'version' => 1,
                'base_json' => $current,
                'board_json' => $current,
            ]);
        }

        $draft->forceFill(['base_json' => $current, 'board_json' => $current])->save();

        return $draft;
    }

    public static function shareUrl(): string
    {
        return URL::temporarySignedRoute('bot-flows.show', now()->addDays(self::LINK_DAYS));
    }
}
