<?php

namespace App\Support;

use App\Actions\Purchases\ReserveNumbersAction;
use App\Actions\WhatsApp\Bot\BotMessages;
use App\Actions\WhatsApp\DispatchOutboundWhatsappMessageAction;
use App\Models\ConversationState;
use App\Models\Customer;
use App\Models\Purchase;
use App\Models\Raffle;
use App\Models\RafflePickerIntent;
use InvalidArgumentException;

final class PickerPurchaseOrchestrator
{
    /**
     * @param  list<string>  $numbers
     * @return array{ok:true, purchase:Purchase, customer:Customer, outbound_sent:bool, outbound_status:string, outbound_error:?string}
     */
    public static function confirmFromIntent(Customer $customer, Raffle $raffle, RafflePickerIntent $intent, array $numbers): array
    {
        if ($intent->consumed_at !== null) {
            throw new InvalidArgumentException('Esta selección visual ya fue usada anteriormente. Si deseas continuar, vuelve al selector y genera una nueva selección.');
        }
        if ($intent->isExpired()) {
            throw new InvalidArgumentException('La selección visual ya venció. Vuelve al selector de números y genera una nueva selección para continuar.');
        }
        if ($raffle->status !== 'published') {
            throw new InvalidArgumentException('La rifa asociada a esta selección ya no está disponible para compra.');
        }

        $state = ConversationState::query()->firstOrCreate(
            [
                'customer_id' => $customer->id,
                'channel' => 'whatsapp',
            ],
            [
                'status' => 'main_menu',
            ]
        );

        if ($state->purchase !== null && in_array($state->purchase->status, ['reserved', 'payment_submitted', 'under_review', 'rejected'], true)) {
            throw new InvalidArgumentException('Ya tienes una compra en curso. Envía tu comprobante, espera la revisión o escribe CANCELAR si deseas liberar tu reserva actual antes de iniciar otra compra.');
        }

        if ($numbers === [] || count($numbers) !== $intent->quantity) {
            throw new InvalidArgumentException('La selección visual no es válida para continuar. Vuelve al selector y genera una nueva selección.');
        }

        try {
            $purchase = app(ReserveNumbersAction::class)->execute(
                $customer,
                $raffle,
                $numbers,
                'manual',
                self::buildPickerTraceMetadata($intent),
            );
        } catch (InvalidArgumentException) {
            throw new InvalidArgumentException('La disponibilidad de los números seleccionados cambió antes de finalizar la compra. Vuelve al selector visual y elige nuevamente.');
        }

        $intent->forceFill([
            'consumed_at' => now(),
            'consumed_by_customer_id' => $customer->id,
        ])->save();

        $outbound = self::dispatchOutboundText($customer, app(BotMessages::class)->renderReservationConfirmation($purchase)->body);

        return [
            'ok' => true,
            'purchase' => $purchase,
            'customer' => $customer,
            'outbound_sent' => $outbound['sent'],
            'outbound_status' => $outbound['status'],
            'outbound_error' => $outbound['error'],
        ];
    }

    /**
     * @return array{sent:bool, status:string, error:?string, message_id:?string}
     */
    public static function dispatchOutboundText(Customer $customer, string $body): array
    {
        try {
            $message = $customer->whatsappMessages()->create([
                'direction' => 'outbound',
                'message_type' => 'text',
                'status' => 'queued',
                'body_text' => $body,
                'payload_json' => ['text' => ['body' => $body], 'source' => 'picker_confirm_api'],
            ]);
            $result = app(DispatchOutboundWhatsappMessageAction::class)->execute($customer, $message, true);

            return [
                'sent' => $result->status === 'sent',
                'status' => $result->status,
                'error' => null,
                'message_id' => $result->provider_message_id,
            ];
        } catch (\Throwable $e) {
            return [
                'sent' => false,
                'status' => 'failed',
                'error' => $e->getMessage(),
                'message_id' => null,
            ];
        }
    }

    /**
     * @return array<string, mixed>
     */
    public static function buildPickerTraceMetadata(RafflePickerIntent $intent): array
    {
        $trace = collect($intent->metadata_json ?? [])
            ->filter(static function (mixed $value): bool {
                if (is_array($value)) {
                    return $value !== [];
                }

                return $value !== null && $value !== '';
            })
            ->all();

        return [
            'picker_trace' => array_merge($trace, [
                'source' => $intent->source ?: 'picker_direct',
                'intent_token' => $intent->token,
                'quantity' => $intent->quantity,
                'selected_numbers' => $intent->selected_numbers_json ?? [],
                'confirmed_via_api' => true,
                'confirmed_at' => now()->toIso8601String(),
            ]),
        ];
    }
}
