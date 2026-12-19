<?php

namespace App\Actions\WhatsApp;

use App\Actions\Content\ResolvePublishedContentAction;
use App\Actions\Conversations\HumanHandoffAction;
use App\Actions\WhatsApp\Bot\BotKeywords;
use App\Actions\WhatsApp\Bot\BotMessages;
use App\Actions\WhatsApp\Bot\BotRaffles;
use App\Actions\WhatsApp\Bot\InboundNormalizer;
use App\Actions\WhatsApp\Bot\MainMenuFlow;
use App\Actions\WhatsApp\Bot\OnboardingFlow;
use App\Actions\WhatsApp\Bot\PaymentFlow;
use App\Actions\WhatsApp\Bot\PurchaseFlow;
use App\Actions\WhatsApp\Bot\TicketFlow;
use App\Jobs\StoreInboundWhatsappMediaJob;
use App\Models\ConversationState;
use App\Models\Customer;
use App\Models\Purchase;
use App\Models\WhatsappMessage;
use App\Support\WhatsAppReply;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Punto de entrada del bot de WhatsApp: identifica al cliente, guarda el
 * mensaje, decide qué flujo responde (ver App\Actions\WhatsApp\Bot) y envía
 * la respuesta.
 */
class ProcessIncomingWhatsappMessageAction
{
    public function __construct(
        protected BotKeywords $botKeywords,
        protected BotMessages $botMessages,
        protected BotRaffles $botRaffles,
        protected InboundNormalizer $inboundNormalizer,
        protected MainMenuFlow $mainMenuFlow,
        protected OnboardingFlow $onboardingFlow,
        protected PaymentFlow $paymentFlow,
        protected PurchaseFlow $purchaseFlow,
        protected TicketFlow $ticketFlow,
        protected DispatchOutboundWhatsappMessageAction $dispatchOutboundWhatsappMessageAction,
        protected HumanHandoffAction $humanHandoffAction,
        protected ResolvePublishedContentAction $resolvePublishedContentAction,
    ) {}

    /**
     * @param  array<mixed>  $message
     * @param  array<mixed>  $contacts
     * @return array<string, mixed>
     */
    public function execute(array $message, array $contacts = []): array
    {
        $type = (string) Arr::get($message, 'type', '');

        if ($type === 'system' && in_array(Arr::get($message, 'system.type'), ['user_changed_number', 'user_changed_user_id'], true)) {
            return $this->handleIdentityChange($message);
        }

        $customer = $this->resolveCustomer($message, $contacts);

        // Reacciones y avisos del sistema se guardan, pero el bot no responde.
        if (in_array($type, ['reaction', 'system'], true)) {
            $normalized = $this->inboundNormalizer->normalizeMessage($message);
            $stored = WhatsappMessage::query()->firstOrCreate(
                ['provider_message_id' => $normalized['provider_message_id']],
                [
                    'customer_id' => $customer->id,
                    'direction' => 'inbound',
                    'message_type' => $type,
                    'body_text' => $type === 'reaction' ? Arr::get($message, 'reaction.emoji') : Arr::get($message, 'system.body'),
                    'payload_json' => $message,
                    'provider_created_at' => now(),
                ],
            );

            return ['customer_id' => $customer->id, 'stored_message_id' => $stored->id, 'reply' => null];
        }

        $conversationState = ConversationState::query()->firstOrCreate([
            'customer_id' => $customer->id,
            'channel' => 'whatsapp',
        ], [
            'status' => 'main_menu',
        ]);

        $normalizedMessage = $this->inboundNormalizer->normalizeMessage($message);

        $resolvedInbound = $this->resolveInboundMessage($customer, $conversationState, $message, $normalizedMessage);
        $inboundMessage = $resolvedInbound['message'];

        $customer->forceFill([
            'last_interaction_at' => now(),
        ])->save();

        if ($resolvedInbound['duplicate_reply'] instanceof WhatsappMessage) {
            return [
                'customer_id' => $customer->id,
                'conversation_status' => $conversationState->fresh()->status,
                'reply' => $resolvedInbound['duplicate_reply']->body_text,
                'delivery_status' => $resolvedInbound['duplicate_reply']->status,
            ];
        }

        $conversationState = $conversationState->fresh();

        $reply = null;

        if ($conversationState->isHandledByHuman()) {
            $humanResult = $this->handleHumanConversation($customer, $conversationState, $inboundMessage);

            if ($humanResult !== null && ! ($humanResult['wait_notice'] ?? false)) {
                return $humanResult;
            }

            if ($humanResult !== null) {
                $reply = 'Tu mensaje quedó registrado y un asesor te responderá por este chat lo antes posible.'.PHP_EOL.PHP_EOL
                    .'Si prefieres volver a las opciones automáticas, escribe MENU.';
            }
        }

        $reply ??= $this->resolveReply($customer, $conversationState, $inboundMessage);

        if ($reply instanceof WhatsAppReply && $reply->hasButtons()) {
            $outboundMessage = WhatsappMessage::query()->create([
                'customer_id' => $customer->id,
                'direction' => 'outbound',
                'message_type' => 'interactive',
                'body_text' => $reply->body,
                'payload_json' => [
                    'interactive' => $reply->toInteractiveMetaPayload(),
                    'interactive_buttons' => $reply->buttons,
                ],
                'status' => 'generated',
                'provider_created_at' => now(),
            ]);
        } else {
            $bodyText = $reply instanceof WhatsAppReply ? $reply->body : (string) $reply;

            $outboundMessage = WhatsappMessage::query()->create([
                'customer_id' => $customer->id,
                'direction' => 'outbound',
                'message_type' => 'text',
                'body_text' => $bodyText,
                'payload_json' => ['text' => ['body' => $bodyText]],
                'status' => 'generated',
                'provider_created_at' => now(),
            ]);
        }

        $outboundMessage = $this->dispatchOutboundWhatsappMessageAction->execute($customer, $outboundMessage);

        $updatedState = ConversationState::query()
            ->where('customer_id', $customer->id)
            ->where('channel', 'whatsapp')
            ->firstOrFail();

        $updatedState->forceFill([
            'last_inbound_message_id' => $inboundMessage->id,
            'last_outbound_message_id' => $outboundMessage->id,
            'last_user_message_at' => now(),
            'last_bot_message_at' => now(),
        ])->save();

        return [
            'customer_id' => $customer->id,
            'conversation_status' => $updatedState->status,
            'reply' => (string) $reply,
            'reply_buttons' => $reply instanceof WhatsAppReply ? $reply->buttons : [],
            'delivery_status' => $outboundMessage->status,
        ];
    }

    /**
     * Identifica al cliente. Desde los nombres de usuario de WhatsApp, Meta
     * puede no enviar el teléfono (wa_id / from) y siempre envía el BSUID
     * (from_user_id / contacts[].user_id). Se busca primero por BSUID, luego
     * por teléfono, y nunca se usa el BSUID como si fuera un teléfono.
     *
     * @param  array<mixed>  $message
     * @param  array<mixed>  $contacts
     */
    protected function resolveCustomer(array $message, array $contacts): Customer
    {
        $identity = $this->extractIdentity($message, $contacts);
        $phoneDigits = $identity['phone_digits'];
        $userId = $identity['user_id'];

        if ($phoneDigits === null && $userId === null) {
            throw new InvalidArgumentException(
                'El mensaje no trae teléfono ni BSUID válidos. from='.Arr::get($message, 'from', '')
                .' from_user_id='.Arr::get($message, 'from_user_id', ''),
            );
        }

        $phone = $phoneDigits !== null ? Customer::normalizePhone($phoneDigits) : null;
        $byUserId = $userId !== null ? Customer::query()->where('wa_user_id', $userId)->first() : null;
        $byPhone = $phone !== null ? Customer::query()->where('phone', $phone)->first() : null;

        if ($byUserId !== null && $byPhone !== null && ! $byUserId->is($byPhone)) {
            // Dos fichas para la misma persona: se usa la del BSUID (estable) y
            // se deja constancia para que un administrador las revise.
            Log::warning('[WhatsappInbound] BSUID y teléfono apuntan a clientes distintos', [
                'customer_by_user_id' => $byUserId->id,
                'customer_by_phone' => $byPhone->id,
            ]);
        }

        $customer = $byUserId ?? $byPhone ?? new Customer;

        if ($userId !== null && $customer->wa_user_id !== $userId) {
            $customer->wa_user_id = $userId;
        }

        if ($phone !== null) {
            $phoneTakenByOther = $byPhone !== null && ! $byPhone->is($customer);
            if (! $phoneTakenByOther) {
                $customer->phone = $phone;
                $customer->wa_id = $phoneDigits;
            }
        }

        if ($identity['username'] !== null) {
            $customer->wa_username = $identity['username'];
        }

        // El nombre de perfil de WhatsApp se guarda aparte: solo se usa como
        // nombre del cliente mientras este no haya dado el suyo.
        if ($identity['name'] !== null) {
            $customer->wa_profile_name = mb_substr($identity['name'], 0, 255);

            if (! filled($customer->name)) {
                $customer->name = $identity['name'];
            }
        }

        $customer->last_interaction_at = now();
        $customer->save();

        return $customer;
    }

    /**
     * @param  array<mixed>  $message
     * @param  array<mixed>  $contacts
     * @return array{phone_digits: string|null, user_id: string|null, username: string|null, name: string|null}
     */
    protected function extractIdentity(array $message, array $contacts): array
    {
        $from = (string) Arr::get($message, 'from', '');
        $fromUserId = (string) Arr::get($message, 'from_user_id', '');

        // El contacto que corresponde a este mensaje (en lotes puede haber varios).
        $contact = collect($contacts)->first(function ($contact) use ($from, $fromUserId): bool {
            return is_array($contact) && (
                ($fromUserId !== '' && ($contact['user_id'] ?? null) === $fromUserId)
                || ($from !== '' && preg_replace('/\D+/', '', (string) ($contact['wa_id'] ?? '')) === preg_replace('/\D+/', '', $from))
            );
        }) ?? (count($contacts) === 1 ? Arr::first($contacts) : null);
        $contact = is_array($contact) ? $contact : [];

        $phoneRaw = $from !== '' ? $from : (string) ($contact['wa_id'] ?? '');
        $phoneDigits = (string) preg_replace('/\D+/', '', $phoneRaw);
        $userId = $fromUserId !== '' ? $fromUserId : (string) ($contact['user_id'] ?? '');
        $username = trim((string) Arr::get($contact, 'profile.username', ''));
        $name = trim((string) Arr::get($contact, 'profile.name', ''));

        return [
            // Un teléfono E.164 tiene entre 7 y 15 dígitos; un BSUID nunca se toma como teléfono.
            'phone_digits' => ! Customer::isWhatsappUserId($phoneRaw) && strlen($phoneDigits) >= 7 && strlen($phoneDigits) <= 15 ? $phoneDigits : null,
            'user_id' => Customer::isWhatsappUserId($userId) ? $userId : null,
            'username' => $username !== '' ? mb_substr($username, 0, 120) : null,
            'name' => $name !== '' ? $name : null,
        ];
    }

    /**
     * Aviso de Meta cuando la persona cambia de número o de BSUID: se
     * actualiza la ficha existente para no perder su historial ni sus compras.
     *
     * @param  array<mixed>  $message
     * @return array<string, mixed>
     */
    protected function handleIdentityChange(array $message): array
    {
        $previousUserId = (string) Arr::get($message, 'system.previous_user_id', '');
        $newUserId = (string) Arr::get($message, 'system.user_id', '');
        $newPhoneDigits = (string) preg_replace('/\D+/', '', (string) Arr::get($message, 'system.wa_id', ''));
        $oldPhoneDigits = (string) preg_replace('/\D+/', '', (string) Arr::get($message, 'from', ''));

        $customer = ($previousUserId !== '' ? Customer::query()->where('wa_user_id', $previousUserId)->first() : null)
            ?? ($oldPhoneDigits !== '' ? Customer::query()->where('phone', Customer::normalizePhone($oldPhoneDigits))->first() : null);

        if ($customer === null) {
            return ['skipped' => true, 'reason' => 'identity_change_customer_not_found'];
        }

        if (Customer::isWhatsappUserId($newUserId) && ! Customer::query()->where('wa_user_id', $newUserId)->whereKeyNot($customer->id)->exists()) {
            $customer->wa_user_id = $newUserId;
        }

        if (strlen($newPhoneDigits) >= 7 && strlen($newPhoneDigits) <= 15
            && ! Customer::query()->where('phone', Customer::normalizePhone($newPhoneDigits))->whereKeyNot($customer->id)->exists()) {
            $customer->phone = $newPhoneDigits;
            $customer->wa_id = $newPhoneDigits;
        }

        $customer->save();

        WhatsappMessage::query()->firstOrCreate(
            ['provider_message_id' => Arr::get($message, 'id')],
            [
                'customer_id' => $customer->id,
                'direction' => 'inbound',
                'message_type' => 'system',
                'body_text' => Arr::get($message, 'system.body'),
                'payload_json' => $message,
                'provider_created_at' => now(),
            ],
        );

        return ['customer_id' => $customer->id, 'identity_updated' => true, 'reply' => null];
    }

    /**
     * @param  array<mixed>  $message
     * @param  array{type: string, body_text: string|null, provider_message_id: string|null}  $normalizedMessage
     * @return array{message: WhatsappMessage, duplicate_reply: WhatsappMessage|null}
     */
    protected function resolveInboundMessage(
        Customer $customer,
        ConversationState $conversationState,
        array $message,
        array $normalizedMessage,
    ): array {
        $providerMessageId = $normalizedMessage['provider_message_id'];

        if (filled($providerMessageId)) {
            $existingInboundMessage = WhatsappMessage::query()
                ->where('direction', 'inbound')
                ->where('provider_message_id', $providerMessageId)
                ->first();

            if ($existingInboundMessage instanceof WhatsappMessage) {
                $conversationState->loadMissing('lastOutboundMessage');

                $duplicateReply = $conversationState->last_inbound_message_id === $existingInboundMessage->id
                    ? $conversationState->lastOutboundMessage
                    : null;

                return [
                    'message' => $existingInboundMessage,
                    'duplicate_reply' => $duplicateReply instanceof WhatsappMessage ? $duplicateReply : null,
                ];
            }
        }

        $inbound = WhatsappMessage::query()->create([
            'customer_id' => $customer->id,
            'direction' => 'inbound',
            'message_type' => $normalizedMessage['type'],
            'provider_message_id' => $providerMessageId,
            'body_text' => $normalizedMessage['body_text'],
            'payload_json' => $message,
            'provider_created_at' => now(),
        ]);

        if (in_array($inbound->message_type, StoreInboundWhatsappMediaJob::MEDIA_TYPES, true)) {
            StoreInboundWhatsappMediaJob::dispatch($inbound->id);
        }

        return [
            'message' => $inbound,
            'duplicate_reply' => null,
        ];
    }

    protected function resolveReply(Customer $customer, ConversationState $state, WhatsappMessage $inboundMessage): WhatsAppReply|string
    {
        $rawText = trim((string) ($inboundMessage->body_text ?? ''));
        $text = trim(Str::upper($rawText));
        $normText = $this->botKeywords->normalizeKeywordText($text);

        // El saludo solo abre una conversación nueva (primera vez o tras horas sin hablar).
        $this->botMessages->setGreeting(
            $state->last_user_message_at === null
            || $state->last_user_message_at->lt(now()->subHours((int) config('rifax.bot.greeting_gap_hours', 6)))
        );

        if ($this->botKeywords->isMenuCommand($normText)) {
            $this->botRaffles->resetToMainMenu($state);

            return $this->botMessages->renderMainMenu();
        }

        if ($this->botKeywords->isHumanAgentRequest($normText)) {
            $this->humanHandoffAction->request($state, mb_substr($rawText, 0, 1000));

            return $this->resolvePublishedContentAction->byKey(
                'system.handoff.requested',
                [],
                'Listo, un asesor te atenderá por este chat lo antes posible.'.PHP_EOL.PHP_EOL
                .'Mientras tanto el asistente automático queda en pausa. Si prefieres volver a las opciones automáticas, escribe MENU.',
            );
        }

        if ($this->botKeywords->isCancelCommand($normText)) {
            $activePurchase = $state->purchase;
            $hasActiveReservedPurchase = $activePurchase instanceof Purchase
                && in_array($activePurchase->status, ['reserved', 'rejected'], true);

            if ($hasActiveReservedPurchase) {
                return (function () use ($activePurchase): string {
                    $minutes = $activePurchase->raffle?->reservation_timeout_minutes;
                    if (! is_int($minutes) || $minutes < 1) {
                        $minutes = $activePurchase->reserved_until?->diffInRealMinutes(now()) ?? 0;
                    }
                    $minuteLabel = $minutes === 1 ? 'minuto' : 'minutos';
                    $hint = $minutes > 0
                        ? "Tu reserva actual se mantiene por {$minutes} {$minuteLabel} más. Si completas el pago y envías el comprobante en este plazo, conservas tus números."
                        : 'Los números se liberarán en cualquier momento si no completas el pago.';

                    return 'Para evitar que pierdas tu reserva por error, este chat no puede cancelarla automáticamente.'.PHP_EOL.PHP_EOL
                        .$hint.PHP_EOL.PHP_EOL
                        .'Si necesitas ayuda, escribe ASESOR y te atendemos personalmente. Para volver al listado principal escribe MENU.';
                })();
            }

            return 'Actualmente no tienes una reserva activa en curso.'.PHP_EOL.PHP_EOL
                .'Para volver al menú principal escribe MENU.';
        }

        if ($this->botKeywords->isTicketRequest($normText)) {
            return $this->ticketFlow->handle($customer, $this->botKeywords->extractTicketId($normText));
        }

        $this->paymentFlow->resumePendingPurchase($customer, $state, $inboundMessage, $normText);

        if (($mediaReply = $this->replyToNonTextMessage($state, $inboundMessage)) !== null) {
            return $mediaReply;
        }

        // COMPRAR funciona desde el menú y la ayuda, no solo tras una compra cerrada.
        if (in_array($state->status, ['main_menu', 'info_help'], true)
            && $normText !== '1'
            && $this->botKeywords->isRepurchaseShortcut($normText)) {
            $this->botRaffles->resetToMainMenu($state);

            return $this->mainMenuFlow->handleMainMenu($customer, $state->fresh(), '1');
        }

        if ($this->botKeywords->isFaqShortcut($normText)) {
            return $this->mainMenuFlow->handleFaqShortcut($state, $text);
        }

        if (($pickerToken = $this->botKeywords->extractPickerIntentToken($text)) !== null) {
            return $this->purchaseFlow->handlePickerIntent($customer, $state, $pickerToken);
        }

        if ($this->onboardingFlow->shouldRecoverCompletedOnboarding($customer, $state)) {
            return $this->recoverCompletedOnboarding($customer, $state, $text);
        }

        if ($this->mainMenuFlow->shouldReenterClosedPurchaseFlow($state, $normText)) {
            return $this->mainMenuFlow->handleClosedPurchaseReentry($state, $normText);
        }

        return match ($state->status) {
            'main_menu' => $this->mainMenuFlow->handleMainMenu($customer, $state, $text),
            'info_help' => $this->handleHelpMenu($customer, $state, $text, $rawText),
            'purchase_select_raffle' => $this->purchaseFlow->handlePurchaseSelectRaffle($state, $text),
            'purchase_enter_quantity' => $this->purchaseFlow->handlePurchaseEnterQuantity($state, $text),
            'purchase_choose_mode' => $this->purchaseFlow->handlePurchaseChooseMode($customer, $state, $text),
            'purchase_select_numbers' => $this->purchaseFlow->handlePurchaseSelectNumbers($customer, $state, $text),
            'purchase_payment_instructions', 'purchase_rejected' => $this->paymentFlow->handlePaymentProofStep($customer, $state, $inboundMessage),
            'purchase_under_review' => $this->paymentFlow->handlePurchaseUnderReview($customer, $state, $inboundMessage, $normText),
            'purchase_paid' => 'Tu compra ya fue aprobada. Para ver tu boleto escribe VER BOLETO, o escribe MENU para ver las opciones.',
            'purchase_expired' => $this->purchaseFlow->handleExpiredState($customer, $state, $text),
            'onboarding_privacy_consent' => $this->onboardingFlow->handleOnboardingPrivacyConsent($customer, $state, $text, $inboundMessage),
            'onboarding_collect_name' => ($this->onboardingFlow->handleOnboardingCollectName($customer, $state, $rawText) ?? $this->resumePendingAction($customer, $state)),
            'onboarding_collect_document' => ($this->onboardingFlow->handleOnboardingCollectDocument($customer, $state, $rawText) ?? $this->resumePendingAction($customer, $state)),
            default => $this->botMessages->renderMainMenu(),
        };
    }

    /**
     * Audios, videos, stickers, ubicaciones y archivos que no son un comprobante
     * esperado: se responde con claridad sin cambiar el paso de la conversación.
     */
    protected function replyToNonTextMessage(ConversationState $state, WhatsappMessage $inboundMessage): ?string
    {
        $type = $inboundMessage->message_type;

        if (in_array($type, ['text', 'interactive', 'button'], true)) {
            return null;
        }

        $expectingProof = in_array($state->status, ['purchase_payment_instructions', 'purchase_rejected', 'purchase_under_review'], true);

        if ($expectingProof && PaymentFlow::isProofMedia($inboundMessage)) {
            return null;
        }

        $hint = 'Escríbeme lo que necesitas, escribe MENU para ver las opciones o ASESOR para hablar con una persona.';

        if ($expectingProof) {
            return match ($type) {
                'document' => 'Recibimos tu archivo, pero solo podemos tomar comprobantes en foto o PDF. Envía una foto clara o el PDF del comprobante.',
                default => 'Para continuar necesitamos el comprobante de pago en foto o PDF. Envíalo por este chat cuando lo tengas.',
            };
        }

        return match ($type) {
            'image', 'document' => 'Recibimos tu archivo, pero ahora mismo no estamos esperando un comprobante de pago. '.$hint,
            'audio' => 'Recibimos tu audio, pero por ahora solo puedo leer mensajes de texto. '.$hint,
            'video' => 'Recibimos tu video, pero por ahora solo puedo leer mensajes de texto. '.$hint,
            'sticker' => '😊 '.$hint,
            'location', 'contacts' => 'Recibimos tu mensaje, pero por ahora solo puedo leer texto. '.$hint,
            default => 'No pude leer ese tipo de mensaje. '.$hint,
        };
    }

    /**
     * Submenú de ayuda: sus números (1 a 4) no son los del menú principal.
     * Tras responder, se vuelve al menú principal.
     */
    protected function handleHelpMenu(Customer $customer, ConversationState $state, string $text, string $rawText): WhatsAppReply|string
    {
        if (! in_array($text, ['1', '2', '3', '4'], true)) {
            return WhatsAppReply::prefixed('No reconocí esa opción.'.PHP_EOL.PHP_EOL, $this->botMessages->renderHelp());
        }

        $this->botRaffles->resetToMainMenu($state);

        return match ($text) {
            '1' => $this->botMessages->renderConditions(),
            '2' => $this->botMessages->renderPaymentMethods(),
            '3' => $this->botMessages->renderMyNumbers($customer),
            '4' => (function () use ($state, $rawText): WhatsAppReply|string {
                $this->humanHandoffAction->request($state->fresh(), 'Ayuda: opción 4 '.mb_substr($rawText, 0, 100));

                return $this->resolvePublishedContentAction->byKey(
                    'system.handoff.requested',
                    [],
                    'Listo, un asesor te atenderá por este chat lo antes posible.'.PHP_EOL.PHP_EOL
                    .'Mientras tanto el asistente automático queda en pausa. Si prefieres volver a las opciones automáticas, escribe MENU.',
                );
            })(),
        };
    }

    protected function resumePendingAction(Customer $customer, ConversationState $state): WhatsAppReply|string
    {
        $metadata = $state->metadata_json ?? [];
        $pendingAction = (string) ($metadata['pending_action'] ?? '');
        $pendingPickerToken = (string) ($metadata['pending_picker_token'] ?? '');

        unset($metadata['pending_action'], $metadata['pending_picker_token']);

        $state->forceFill([
            'status' => 'main_menu',
            'current_raffle_id' => null,
            'requested_quantity' => null,
            'selection_mode' => null,
            'selected_numbers_json' => [],
            'reservation_id' => null,
            'purchase_id' => null,
            'payment_id' => null,
            'context_expires_at' => null,
            'metadata_json' => $metadata,
        ])->save();

        return match ($pendingAction) {
            'purchase_start' => $this->mainMenuFlow->handleMainMenu($customer, $state->fresh(), '1'),
            'picker_intent' => $pendingPickerToken !== '' ? $this->purchaseFlow->handlePickerIntent($customer, $state->fresh(), $pendingPickerToken) : $this->botMessages->renderMainMenu(),
            default => $this->botMessages->renderMainMenu(),
        };
    }

    protected function recoverCompletedOnboarding(Customer $customer, ConversationState $state, string $text): WhatsAppReply|string
    {
        $pendingAction = (string) (($state->metadata_json ?? [])['pending_action'] ?? '');

        if ($pendingAction !== '') {
            return $this->resumePendingAction($customer, $state);
        }

        $this->botRaffles->resetToMainMenu($state);

        return in_array($text, ['1', '2', '3', '4', '5', '6', '7'], true)
            ? $this->mainMenuFlow->handleMainMenu($customer, $state->fresh(), $text)
            : $this->botMessages->renderMainMenu();
    }

    /**
     * El chat lo atiende (o espera) un agente: se guarda el mensaje sin
     * respuesta automática. Devuelve null cuando el bot debe retomar.
     *
     * @return array<string, mixed>|null
     */
    protected function handleHumanConversation(Customer $customer, ConversationState $state, WhatsappMessage $inboundMessage): ?array
    {
        $normText = $this->botKeywords->normalizeKeywordText(trim(Str::upper((string) ($inboundMessage->body_text ?? ''))));

        $lastHumanActivity = collect([$state->handoff_requested_at, $state->handoff_started_at, $state->last_agent_message_at])
            ->filter()
            ->max();
        $idleMinutes = (int) config('rifax.handoff.idle_release_minutes', 720);
        $isIdle = $idleMinutes > 0 && $lastHumanActivity !== null && $lastHumanActivity->lt(now()->subMinutes($idleMinutes));

        // El cliente siempre puede volver al bot con MENU (esté o no tomado el chat).
        $customerCancelled = $this->botKeywords->isMenuCommand($normText);

        if ($isIdle || $customerCancelled) {
            $state->forceFill([
                'handoff_status' => null,
                'assigned_user_id' => null,
                'handoff_requested_at' => null,
                'handoff_started_at' => null,
                'handoff_reason' => null,
            ])->save();

            return null;
        }

        // Mientras nadie ha tomado el chat, se le confirma al cliente que debe
        // esperar (como máximo una vez cada 30 minutos para no saturarlo).
        $metadata = $state->metadata_json ?? [];
        $lastNotice = isset($metadata['handoff_wait_notice_at']) ? \Illuminate\Support\Carbon::parse($metadata['handoff_wait_notice_at']) : null;
        $sendWaitNotice = $state->handoff_status === ConversationState::HANDOFF_REQUESTED
            && ($lastNotice === null || $lastNotice->lt(now()->subMinutes(30)));

        if ($sendWaitNotice) {
            $metadata['handoff_wait_notice_at'] = now()->toIso8601String();
        }

        $state->forceFill([
            'last_inbound_message_id' => $inboundMessage->id,
            'last_user_message_at' => now(),
            'metadata_json' => $metadata,
        ])->save();

        return [
            'wait_notice' => $sendWaitNotice,
            'customer_id' => $customer->id,
            'conversation_status' => $state->status,
            'handoff_status' => $state->handoff_status,
            'reply' => null,
            'delivery_status' => null,
        ];
    }
}
