<?php

namespace App\Actions\WhatsApp;

use App\Actions\WhatsApp\Bot\BotMessages;
use App\Models\ContentEntry;
use App\Models\Purchase;
use App\Support\WhatsAppReply;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;

class SendPurchasePaidWhatsappNotificationAction
{
    private const BODY = 'Hola {customer_name}, tu pago para la rifa {raffle_title} fue *exitoso*. Tu boleto es el *{ticket_code}*.';

    public function __construct(
        protected QueueOutboundWhatsappMessageAction $queueOutboundWhatsappMessageAction,
    ) {
    }

    public function execute(Purchase $purchase): void
    {
        $purchase->loadMissing(['customer', 'raffle', 'conversationStates']);
        $purchase->loadMissing('ticket');

        if ($purchase->customer === null) {
            return;
        }

        $contentEntry = ContentEntry::query()
            ->where('status', 'published')
            ->where('channel', 'whatsapp')
            ->where('locale', 'es')
            ->where('trigger_intent', 'payment_approved_ticket')
            ->orderByDesc('priority')
            ->first();

        $variables = [
            'customer_name' => $purchase->customer->name ?: 'cliente',
            'raffle_title' => $purchase->raffle_title_snapshot ?: $purchase->raffle?->title ?: 'tu rifa',
            'ticket_code' => $purchase->ticket?->code ?: 'P-'.str_pad((string) $purchase->id, 6, '0', STR_PAD_LEFT),
            'ticket_url' => $purchase->ticket?->public_url ?: '',
        ];

        $bodyText = $this->renderTemplate($contentEntry?->body_text ?: self::BODY, $variables);

        if ($this->shouldUseTemplateBridge($purchase) && $contentEntry !== null && $contentEntry->type === 'template_bridge') {
            $payloadJson = [
                'template' => [
                    'name' => (string) Arr::get($contentEntry->variables_json, 'template_name', 'payment_approved_ticket'),
                    'language' => [
                        'code' => (string) Arr::get(
                            $contentEntry->variables_json,
                            'language',
                            config('services.whatsapp.default_template_language', 'es'),
                        ),
                    ],
                    'components' => [[
                        'type' => 'body',
                        'parameters' => collect(Arr::get($contentEntry->variables_json, 'body_parameters', ['customer_name', 'raffle_title']))
                            ->map(fn (string $parameter): array => [
                                'type' => 'text',
                                'text' => (string) ($variables[$parameter] ?? ''),
                            ])
                            ->values()
                            ->all(),
                    ]],
                ],
                'template_bridge' => [
                    'intent' => 'payment_approved_ticket',
                ],
                'ticket_id' => $purchase->ticket?->id,
            ];

            $this->queueOutboundWhatsappMessageAction->execute(
                customer: $purchase->customer,
                messageType: 'template',
                bodyText: $bodyText,
                payloadJson: $payloadJson,
            );

            return;
        }

        $this->queueReply($purchase, self::reply($bodyText, $purchase->ticket?->public_url));
    }

    /**
     * "Ver boleto" abre la página de una vez; los otros botones van en un segundo
     * mensaje porque WhatsApp no los admite junto a uno con enlace.
     */
    public static function reply(string $body, ?string $ticketUrl): WhatsAppReply
    {
        $buttons = [BotMessages::LEGAL_BUTTON, BotMessages::MENU_BUTTON];

        return filled($ticketUrl)
            ? WhatsAppReply::link($body, 'Ver boleto', $ticketUrl, WhatsAppReply::make('¿Necesitas algo más?', $buttons))
            : WhatsAppReply::make($body, $buttons);
    }

    /**
     * Pago aprobado pero falta el nombre: se confirma el pago y se pide.
     */
    public function askForData(Purchase $purchase, string $prompt): void
    {
        $raffleTitle = $purchase->raffle_title_snapshot ?: $purchase->raffle?->title ?: 'tu rifa';

        $this->queueReply($purchase, WhatsAppReply::make(
            "Tu pago para la rifa {$raffleTitle} fue *exitoso*.".PHP_EOL.PHP_EOL.$prompt,
        ));
    }

    protected function queueReply(Purchase $purchase, WhatsAppReply $reply): void
    {
        $this->queueOutboundWhatsappMessageAction->execute(
            customer: $purchase->customer,
            messageType: $reply->isInteractive() ? 'interactive' : 'text',
            bodyText: $reply->messageBody(),
            payloadJson: $reply->toMessagePayload() + ['ticket_id' => $purchase->ticket?->id],
        );

        if ($reply->followUp !== null) {
            $this->queueReply($purchase, $reply->followUp);
        }
    }

    protected function shouldUseTemplateBridge(Purchase $purchase): bool
    {
        $conversationState = $purchase->conversationStates()
            ->latest('updated_at')
            ->first();

        if ($conversationState?->last_user_message_at === null) {
            return true;
        }

        return $conversationState->last_user_message_at->lt(now()->subHours(24));
    }

    /**
     * @param  array<string, string>  $variables
     */
    protected function renderTemplate(?string $template, array $variables): string
    {
        if ($template === null || $template === '') {
            return '';
        }

        return collect($variables)->reduce(
            fn (string $text, string $value, string $key): string => Str::replace('{'.$key.'}', $value, $text),
            $template,
        );
    }
}
