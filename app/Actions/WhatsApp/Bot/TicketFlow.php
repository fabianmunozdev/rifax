<?php

namespace App\Actions\WhatsApp\Bot;

use App\Actions\WhatsApp\SendTicketDocumentWhatsappAction;
use App\Models\ConversationState;
use App\Models\Customer;
use App\Models\Purchase;
use App\Support\WhatsAppReply;

/**
 * Entrega del boleto cuando el cliente lo pide (botón "Ver boleto" o texto).
 */
class TicketFlow
{
    /** Un botón por boleto, y WhatsApp admite tres. */
    private const MAX_TICKETS = 3;

    public function __construct(
        protected OnboardingFlow $onboardingFlow,
        protected SendTicketDocumentWhatsappAction $sendTicketDocumentWhatsappAction,
    ) {}

    public function handle(Customer $customer, ConversationState $state, ?int $ticketId = null): WhatsAppReply|string
    {
        // Siempre dentro de las compras del cliente: el número del botón no da acceso a boletos ajenos.
        $tickets = Purchase::query()
            ->where('customer_id', $customer->id)
            ->where('status', 'paid')
            ->whereHas('ticket', fn ($query) => $query
                ->whereNotNull('public_url')
                ->when($ticketId !== null, fn ($query) => $query->whereKey($ticketId)))
            ->with(['customer', 'ticket', 'numbers', 'raffle'])
            ->latest('paid_at')
            ->latest('id')
            ->take(self::MAX_TICKETS)
            ->get();

        $menu = [['id' => 'paid_menu', 'title' => 'Menú']];

        if ($tickets->isEmpty()) {
            return WhatsAppReply::make('Aún no tienes un boleto disponible. Lo recibirás por este chat cuando aprobemos tu pago.', [
                ['id' => 'menu_3', 'title' => 'Mis compras'],
                ...$menu,
            ]);
        }

        // El boleto lleva nombre y cédula: si faltan, se piden antes de enviarlo.
        if (! $this->onboardingFlow->hasDeclined($customer)
            && ($prompt = $this->onboardingFlow->askForPurchaseData($customer, $state, $tickets->first())) !== null) {
            return $prompt;
        }

        if ($tickets->count() === 1) {
            $purchase = $tickets->first();
            $this->sendTicketDocumentWhatsappAction->execute($purchase, customerIsWriting: true);

            return WhatsAppReply::link(
                'Este es tu boleto:'.PHP_EOL.PHP_EOL.$this->describe($purchase),
                'Ver boleto',
                $purchase->ticket->public_url,
            );
        }

        return WhatsAppReply::make(
            'Elige el boleto que quieres ver:'.PHP_EOL.PHP_EOL.$tickets->map($this->describe(...))->implode(PHP_EOL.PHP_EOL),
            $tickets->map(fn (Purchase $purchase): array => [
                'id' => 'view_ticket:'.$purchase->ticket->id,
                'title' => (string) $purchase->ticket->code,
            ])->all(),
        );
    }

    protected function describe(Purchase $purchase): string
    {
        return '• '.($purchase->raffle_title_snapshot ?: $purchase->raffle?->title ?: 'Rifa').PHP_EOL
            .'  Boleto: '.$purchase->ticket->code.PHP_EOL
            .'  Números: '.($purchase->numbers->pluck('number')->implode(', ') ?: '-');
    }
}
