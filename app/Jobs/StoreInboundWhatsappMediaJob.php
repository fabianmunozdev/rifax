<?php

namespace App\Jobs;

use App\Actions\WhatsApp\DownloadWhatsappMediaToStorageAction;
use App\Models\WhatsappMessage;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Arr;
use Throwable;

/**
 * Descarga a disco privado la foto, audio, video, documento o sticker que envió
 * el cliente, para verlo en el chat del panel. Meta borra sus copias con el
 * tiempo, por eso se guarda apenas llega.
 */
class StoreInboundWhatsappMediaJob implements ShouldQueue
{
    use Queueable;

    public const MEDIA_TYPES = ['image', 'audio', 'video', 'document', 'sticker'];

    public const DISK = 'local';

    public int $tries = 4;


    /** @var array<int, int> */
    public array $backoff = [30, 120, 600];

    public function __construct(public int $whatsappMessageId)
    {
        $this->afterCommit();
    }

    public function handle(DownloadWhatsappMediaToStorageAction $download): void
    {
        $message = WhatsappMessage::query()->find($this->whatsappMessageId);

        if ($message === null || filled(Arr::get($message->payload_json, 'media.path'))) {
            return;
        }

        $type = $message->message_type;
        $mediaId = (string) Arr::get($message->payload_json, $type.'.id', '');

        if (! in_array($type, self::MEDIA_TYPES, true) || $mediaId === '') {
            return;
        }

        $path = sprintf('whatsapp-media/%d/%d-%s', $message->customer_id, $message->id, preg_replace('/[^A-Za-z0-9]/', '', $mediaId));

        try {
            $result = $download->execute($mediaId, self::DISK, $path);
        } catch (Throwable $exception) {
            // Nunca se lanza: un archivo que no se pudo bajar no debe frenar al bot.
            $this->remember($message, ['error' => mb_substr($exception->getMessage(), 0, 500)]);
            report($exception);

            if ($this->job !== null && $this->attempts() < $this->tries) {
                $this->release($this->backoff[$this->attempts() - 1] ?? 600);
            }

            return;
        }

        $this->remember($message, [
            'disk' => $result['disk'],
            'path' => $result['path'],
            'mime_type' => $result['mime_type'] ?? Arr::get($message->payload_json, $type.'.mime_type'),
            'file_size' => $result['file_size'],
            'filename' => Arr::get($message->payload_json, 'document.filename'),
            'error' => null,
        ]);
    }

    /**
     * @param  array<string, mixed>  $media
     */
    protected function remember(WhatsappMessage $message, array $media): void
    {
        $payload = $message->payload_json ?? [];
        $payload['media'] = array_merge($payload['media'] ?? [], $media);
        $message->forceFill(['payload_json' => $payload])->save();
    }
}
