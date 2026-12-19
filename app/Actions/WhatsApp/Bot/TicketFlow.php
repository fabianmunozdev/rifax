<?php

namespace App\Actions\WhatsApp\Bot;

use App\Actions\WhatsApp\SendTicketDocumentWhatsappAction;
use App\Models\Customer;
use App\Models\Purchase;
use App\Support\WhatsAppReply;

/**
 * Entrega del boleto cuando el cliente lo pide (botón "Ver boleto" o texto).
 */
class TicketFlow
{
    private const MAX_TICKETS = 5;

    public function __construct(
        protected SendTicketDocumentWhatsappAction $sendTicketDocumentWhatsappAction,
    ) {}

    public function handle(Customer $customer, ?int $ticketId = null): WhatsAppReply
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

        if ($tickets->count() === 1) {
            $this->sendTicketDocumentWhatsappAction->execute($tickets->first(), customerIsWriting: true);
        }

        $list = $tickets->map(fn (Purchase $purchase): string => '• '.($purchase->raffle_title_snapshot ?: $purchase->raffle?->title ?: 'Rifa').PHP_EOL
            .'  Números: '.($purchase->numbers->pluck('number')->implode(', ') ?: '-').PHP_EOL
            .'  '.$purchase->ticket->public_url)->implode(PHP_EOL.PHP_EOL);

        return WhatsAppReply::make(
            ($tickets->count() === 1 ? 'Este es tu boleto:' : 'Estos son tus boletos más recientes:').PHP_EOL.PHP_EOL.$list,
            $menu,
        );
    }
}
