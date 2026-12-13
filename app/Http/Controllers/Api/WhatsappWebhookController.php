<?php

namespace App\Http\Controllers\Api;

use App\Actions\WhatsApp\ProcessIncomingWhatsappMessageAction;
use App\Actions\WhatsApp\ProcessWhatsappStatusUpdateAction;
use App\Actions\WhatsApp\ValidateIncomingWhatsappWebhookSignatureAction;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;
use Symfony\Component\HttpFoundation\Response;

class WhatsappWebhookController extends Controller
{
    public function verify(Request $request): Response
    {
        $mode = (string) $request->query('hub_mode');
        $token = (string) $request->query('hub_verify_token');
        $challenge = (string) $request->query('hub_challenge');

        $expectedToken = (string) config('services.whatsapp.webhook_verify_token');

        abort_unless(
            $mode === 'subscribe' && $expectedToken !== '' && $token !== '' && hash_equals($expectedToken, $token),
            Response::HTTP_FORBIDDEN,
        );

        return response($challenge, Response::HTTP_OK, [
            'Content-Type' => 'text/plain',
        ]);
    }

    public function handle(
        Request $request,
        ProcessIncomingWhatsappMessageAction $processor,
        ProcessWhatsappStatusUpdateAction $statusProcessor,
        ValidateIncomingWhatsappWebhookSignatureAction $signatureValidator,
    ): JsonResponse
    {
        if (! $signatureValidator->execute($request)) {
            return response()->json([
                'message' => 'Forbidden',
            ], Response::HTTP_FORBIDDEN);
        }

        Log::info('[WhatsappWebhook] inbound raw payload', [
            'payload' => $request->input(),
            'ip' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        // Si un mensaje falla por un error inesperado, los demás del lote se
        // procesan igual y se responde 500 para que Meta reintente. Los ya
        // guardados no se duplican: se reconocen por su id de WhatsApp.
        $failed = false;

        $responses = collect($request->input('entry', []))
            ->flatMap(function (array $entry) use ($processor, $statusProcessor, &$failed) {
                return collect($entry['changes'] ?? [])
                    ->flatMap(function (array $change) use ($processor, $statusProcessor, &$failed) {
                        $value = $change['value'] ?? [];
                        $contacts = $value['contacts'] ?? [];
                        $messageResponses = collect($value['messages'] ?? [])
                            ->map(function (array $message) use ($processor, $contacts, &$failed): array {
                                try {
                                    return $processor->execute($message, $contacts);
                                } catch (InvalidArgumentException $e) {
                                    Log::warning('[WhatsappWebhook] Skipping inbound without sender identity: '
                                        .$e->getMessage().' message_id='.($message['id'] ?? ''));

                                    return [
                                        'skipped' => true,
                                        'reason' => $e->getMessage(),
                                    ];
                                } catch (Throwable $e) {
                                    report($e);
                                    $failed = true;

                                    return ['failed' => true, 'message_id' => $message['id'] ?? null];
                                }
                            });

                        $statusResponses = collect($value['statuses'] ?? [])
                            ->map(function (array $status) use ($statusProcessor, &$failed): array {
                                try {
                                    return $statusProcessor->execute($status);
                                } catch (Throwable $e) {
                                    report($e);
                                    $failed = true;

                                    return ['failed' => true, 'status_id' => $status['id'] ?? null];
                                }
                            });

                        return $messageResponses
                            ->concat($statusResponses)
                            ->all();
                    });
            })
            ->values();

        return response()->json([
            'processed' => $responses->isNotEmpty(),
            'responses' => $responses,
        ], $failed ? Response::HTTP_INTERNAL_SERVER_ERROR : Response::HTTP_OK);
    }
}
