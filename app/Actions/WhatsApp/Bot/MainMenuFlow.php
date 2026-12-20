<?php

namespace App\Actions\WhatsApp\Bot;

use App\Models\ConversationState;
use App\Models\Customer;
use App\Models\RaffleInterest;
use App\Support\WhatsAppReply;

/**
 * Menú principal, atajos de preguntas frecuentes, registro para la próxima rifa
 * y regreso tras una compra cerrada.
 */
class MainMenuFlow
{
    public function __construct(
        protected BotKeywords $botKeywords,
        protected BotMessages $botMessages,
        protected BotRaffles $botRaffles,
        protected OnboardingFlow $onboardingFlow,
        protected PurchaseFlow $purchaseFlow,
    ) {}

    public function handleMainMenu(Customer $customer, ConversationState $state, string $text, bool $opensConversation = false): WhatsAppReply|string
    {
        return match ($text) {
            '1' => $this->purchaseFlow->start($state),
            '2' => $this->purchaseFlow->start($state, 'manual'),
            '3' => $this->botMessages->renderMyNumbers($customer),
            '4' => $this->botMessages->renderDrawInfo(),
            '5' => $this->botMessages->renderUpcomingRaffle(),
            '6' => $this->botMessages->renderLegal(),
            '7' => $this->botMessages->renderHelp(),
            default => $opensConversation || $text === '' || $this->botKeywords->isGreeting($this->botKeywords->normalizeKeywordText($text))
                ? $this->botMessages->renderWelcome()
                : $this->botMessages->renderWelcome(BotMessages::NOT_UNDERSTOOD),
        };
    }


    /**
     * Solo recoge los datos de quien quiere el descuento; todavía no lo aplica a ninguna compra.
     */
    public function registerInterest(Customer $customer, ConversationState $state): WhatsAppReply|string
    {
        if (($prompt = $this->onboardingFlow->askForInterestName($customer, $state)) !== null) {
            return $prompt;
        }

        $raffle = $this->botRaffles->getUpcomingRaffle();

        RaffleInterest::query()->updateOrCreate(
            ['customer_id' => $customer->id, 'raffle_id' => $raffle?->id],
            [
                'name' => $customer->name,
                'phone' => $customer->phone,
                'raffle_title' => $raffle?->title,
                'discount_percent' => RaffleInterest::DISCOUNT_PERCENT,
            ],
        );

        // Si tiene una compra en curso, la conversación vuelve a ella.
        if ($state->purchase !== null) {
            $this->onboardingFlow->restorePurchaseState($state);
        } else {
            $this->botRaffles->resetToMainMenu($state);
        }

        return $this->botMessages->renderInterestRegistered($customer, $raffle);
    }

    public function shouldReenterClosedPurchaseFlow(ConversationState $state, string $text): bool
    {
        if (! in_array($state->status, ['purchase_paid', 'purchase_expired'], true)) {
            return false;
        }

        if ($state->purchase !== null && in_array($state->purchase->status, ['reserved', 'payment_submitted', 'rejected'], true)) {
            return false;
        }

        return $state->status === 'purchase_paid'
            || $text === ''
            || $this->botKeywords->isGreeting($text)
            || $this->botKeywords->isRepurchaseShortcut($text);
    }

    public function handleClosedPurchaseReentry(ConversationState $state, string $text): WhatsAppReply|string
    {
        $this->botRaffles->resetToMainMenu($state);

        return $this->botKeywords->isRepurchaseShortcut($text)
            ? $this->purchaseFlow->start($state)
            : $this->handleMainMenu($state->customer, $state, $text);
    }

    public function handleFaqShortcut(ConversationState $state, string $text): WhatsAppReply|string
    {
        $norm = $this->botKeywords->normalizeKeywordText($text);

        return match (true) {
            $this->botKeywords->containsAnyKeyword($norm, ['AYUDA']) => $this->botMessages->renderHelp(),
            $this->botKeywords->containsAnyKeyword($norm, BotKeywords::LEGAL_KEYWORDS) => $this->botMessages->renderLegal(),
            $this->botKeywords->containsAnyKeyword($norm, ['MIS COMPRAS']) => $this->botMessages->renderMyNumbers($state->customer),
            $this->botKeywords->containsAnyKeyword($norm, BotKeywords::UPCOMING_KEYWORDS) => $this->botMessages->renderUpcomingRaffle(),
            $this->botKeywords->containsAnyKeyword($norm, ['PAGOS', 'METODOS DE PAGO']) => $this->botMessages->renderPaymentMethods(),
            $this->botKeywords->containsAnyKeyword($norm, ['SORTEO']) => $this->botMessages->renderDrawDate($state),
            default => $this->botMessages->renderWelcome(),
        };
    }
}
