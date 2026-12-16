<?php

namespace App\Http\Controllers\Admin;

use App\Enums\PanelPermission;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\WhatsappMessage;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sirve al panel la foto, audio, video o documento que envió un cliente.
 * Privado: solo para usuarios del panel que pueden ver conversaciones.
 */
class WhatsappMediaController extends Controller
{
    public function show(Request $request, WhatsappMessage $whatsappMessage): Response
    {
        $user = $request->user();

        if ($user === null) {
            return redirect()->guest(route('filament.admin.auth.login'));
        }

        abort_unless($user instanceof User && $user->hasPanelPermission(PanelPermission::ConversationsView), 403);

        $path = (string) Arr::get($whatsappMessage->payload_json, 'media.path', '');
        $disk = Storage::disk((string) Arr::get($whatsappMessage->payload_json, 'media.disk', 'local'));

        abort_if($path === '' || ! $disk->exists($path), 404);

        $mime = (string) (Arr::get($whatsappMessage->payload_json, 'media.mime_type') ?: $disk->mimeType($path) ?: 'application/octet-stream');
        $filename = (string) (Arr::get($whatsappMessage->payload_json, 'media.filename') ?: basename($path));

        return $disk->response($path, $filename, [
            'Content-Type' => $mime,
            'Cache-Control' => 'private, max-age=3600',
            'X-Content-Type-Options' => 'nosniff',
        ], $request->boolean('download') ? 'attachment' : 'inline');
    }
}
