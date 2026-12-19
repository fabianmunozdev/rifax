<?php

namespace App\Support\BotFlow;

use App\Actions\Content\ResolvePublishedContentAction;
use App\Actions\WhatsApp\Bot\BotMessages;
use App\Models\Purchase;
use App\Models\PurchaseNumber;
use App\Models\Raffle;
use App\Support\WhatsAppReply;
use Illuminate\Database\Eloquent\Collection;

/**
 * Los flujos del bot como conversaciones de ejemplo, para revisarlos con el cliente.
 *
 * Los textos salen de BotMessages siempre que se puede. Los que viven dentro de otros
 * flujos están copiados aquí; BotFlowCatalogTest avisa si dejan de coincidir con el bot.
 */
class BotFlowCatalog
{
    private const RAFFLE = 'Moto Pulsar NS200';

    private const HANDOFF = "Listo, un asesor te atenderá por este chat lo antes posible.\n\nMientras tanto el asistente automático queda en pausa. Si prefieres volver a las opciones automáticas, escribe MENU.";

    private const HINT = 'Escríbeme lo que necesitas, escribe MENU para ver las opciones o ASESOR para hablar con una persona.';

    public function __construct(
        protected BotMessages $messages,
        protected ResolvePublishedContentAction $content,
    ) {}

    /**
     * @return list<array{id: string, title: string, summary: string, steps: list<array<string, mixed>>}>
     */
    public function flows(): array
    {
        $raffle = $this->sampleRaffle();
        $purchase = $this->samplePurchase($raffle);

        $this->messages->setGreeting(true);
        $menu = $this->messages->renderMainMenu();
        $this->messages->setGreeting(false);
        $shortMenu = $this->messages->renderMainMenu();
        $this->messages->setGreeting(true);

        $menuPaths = [
            ['1 Comprar', 'registro'], ['2 Números disponibles', 'menu'], ['3 Mis números', 'menu'],
            ['4 Estadísticas', 'menu'], ['5 Próximas rifas', 'menu'], ['6 Condiciones y privacidad', 'menu'], ['7 Ayuda', 'ayuda'],
        ];
        $menuButtons = ['registro', 'menu', 'ayuda'];

        return [
            $this->flow('inicio', 'Saludo y menú', 'Lo primero que ve quien escribe.', [
                $this->client('Hola'),
                $this->bot($menu, $menuButtons, $menuPaths),
                $this->note('El saludo solo sale al empezar la conversación o después de 6 horas sin hablar. Si el cliente escribe MENU en cualquier momento, recibe este mensaje:'),
                $this->client('MENU'),
                $this->bot($shortMenu, $menuButtons, $menuPaths),
            ]),

            $this->flow('registro', 'Registro del cliente', 'Solo la primera vez que compra.', [
                $this->client('Comprar'),
                $this->bot($this->messages->renderPrivacyConsentPrompt(), [null, 'registro-no'], [['ACEPTO', 'registro'], ['NO ACEPTO', 'registro-no']]),
                $this->client('Acepto'),
                $this->bot($this->messages->renderCollectNamePrompt()),
                $this->client('Ana Pérez'),
                $this->bot($this->messages->renderCollectDocumentPrompt()),
                $this->client('1020304050'),
                $this->note('Con el registro completo, el bot sigue con la compra sin que el cliente tenga que pedirla otra vez.', [['Sigue', 'compra']]),
            ]),

            $this->flow('registro-no', 'No acepta el tratamiento de datos', 'La compra se detiene.', [
                $this->client('No acepto'),
                $this->bot("Entendido. No continuaremos con la compra sin tu autorización.\n\n".$shortMenu->body, [], $menuPaths),
            ]),

            $this->flow('compra', 'Compra de números', 'Desde elegir la rifa hasta apartar los números.', [
                $this->bot($this->messages->renderRaffleSelection($raffle), [null, 'inicio'], [['1 Continuar', 'compra'], ['2 Volver al menú', 'inicio']]),
                $this->client('Continuar'),
                $this->bot($this->messages->renderQuantityPrompt($raffle)),
                $this->client('2'),
                $this->bot($this->messages->renderChooseMode(), ['compra', 'compra-aleatoria'], [['1 Elegir manualmente', 'compra'], ['2 Asignación aleatoria', 'compra-aleatoria']]),
                $this->client('Elegir yo'),
                $this->bot("Escoge aquí tus números:\n".url('/rifa/ejemplo')),
                $this->note('El cliente abre el enlace, escoge sus números en la página y confirma. El bot le escribe en el chat:'),
                $this->bot($this->messages->renderReservationConfirmation($purchase)),
                $this->note('Desde aquí corre el tiempo de la reserva.', [['Envía el comprobante', 'pago'], ['Se acaba el tiempo', 'vencida']]),
            ]),

            $this->flow('compra-aleatoria', 'Números al azar', 'El bot escoge los números.', [
                $this->client('Aleatorio'),
                $this->bot($this->messages->renderReservationConfirmation($purchase)),
                $this->note('Sigue igual que la compra con números elegidos.', [['Envía el comprobante', 'pago'], ['Se acaba el tiempo', 'vencida']]),
            ]),

            $this->flow('varias-rifas', 'Compra con varias rifas activas', 'Cuando hay más de una rifa a la venta.', [
                $this->client('Comprar'),
                $this->bot($this->messages->renderRaffleOptions(new Collection([$raffle, $this->sampleRaffle('Casco KYT', 10000)]))),
                $this->client('1'),
                $this->bot($this->messages->renderQuantityPrompt($raffle), [], [['Escribe la cantidad', 'compra']]),
            ]),

            $this->flow('pago', 'Pago y boleto', 'Comprobante, revisión y aprobación.', [
                $this->client('Foto del comprobante', 'image'),
                $this->bot("Hemos recibido tu comprobante y tu compra está en revisión.\n\nTe avisaremos por este medio cuando el pago sea aprobado o rechazado.\n\nSi necesitas reemplazar el comprobante antes de la revisión, escribe REEMPLAZAR y envía el nuevo comprobante."),
                $this->note('El equipo revisa el comprobante en el panel.', [['Lo aprueba', 'pago'], ['Lo rechaza', 'rechazado'], ['El cliente lo cambia', 'reemplazo']]),
                $this->bot(WhatsAppReply::make(
                    $this->template('payment_approved_ticket', 'Hola {customer_name}, tu pago para {raffle_title} fue aprobado. Puedes ver tu boleto aquí: {ticket_url} Cualquier novedad te la comunicaremos por este medio. Gracias por participar.'),
                    [['id' => 'view_ticket', 'title' => 'Ver boleto'], ['id' => 'paid_menu', 'title' => 'Menú']],
                ), ['pago', 'inicio']),
                $this->bot('Tu boleto para '.self::RAFFLE.' ya está disponible.', [], [], 'document'),
                $this->client('Ver boleto'),
                $this->note('El bot envía otra vez la imagen del boleto, con sus números y el enlace.'),
            ]),

            $this->flow('reemplazo', 'Cambiar el comprobante', 'Antes de que el equipo lo revise.', [
                $this->client('REEMPLAZAR'),
                $this->bot('Listo. Envía la nueva foto o PDF del comprobante en el siguiente mensaje para reemplazar el comprobante actual.'),
                $this->client('Foto del nuevo comprobante', 'image'),
                $this->bot('Hemos reemplazado tu comprobante y la compra sigue en revisión. Te avisaremos cuando tengamos una respuesta.'),
            ]),

            $this->flow('rechazado', 'Pago rechazado', 'El comprobante no sirvió.', [
                $this->note('Al rechazar el pago, el equipo escribe el motivo en el panel y el bot le avisa al cliente:'),
                $this->bot($this->template('payment_rejected', "Hola {customer_name}, revisamos tu comprobante para la rifa {raffle_title} y no pudimos aprobar el pago.\n\nMotivo: {reason}\n\nEnvía una foto o PDF del nuevo comprobante por este chat lo antes posible para conservar tus números.")),
                $this->note('Si el cliente escribe otra cosa en lugar de enviar el comprobante:'),
                $this->client('Hola'),
                $this->bot("Tu pago fue rechazado. Envía una foto o PDF del nuevo comprobante para continuar.\n\n".$this->messages->renderPaymentWaitingReminder($purchase)->body),
                $this->client('Foto del nuevo comprobante', 'image'),
                $this->note('La compra vuelve a revisión.', [['Sigue', 'pago']]),
            ]),

            $this->flow('vencida', 'Se vence la reserva', 'No envió el comprobante a tiempo.', [
                $this->note('Unos 5 minutos antes de que se acabe el tiempo:'),
                $this->bot($this->template('purchase_payment_reminder', 'Hola {customer_name}, tu compra en {raffle_title} sigue pendiente de pago. Si deseas conservar tus números, comparte tu comprobante por este chat antes de {reservation_expires_at}.')),
                $this->note('Si no llega el comprobante, los números quedan libres y el bot escribe:'),
                $this->bot(WhatsAppReply::make(
                    $this->template('purchase_expired', 'Hola {customer_name}, tu reserva para {raffle_title} venció y tus números fueron liberados. Si quieres participar de nuevo, escribe COMPRAR o toca el botón para continuar.'),
                    [['id' => 'expired_new_purchase', 'title' => 'Comprar de nuevo'], ['id' => 'expired_menu', 'title' => 'Menú']],
                ), ['compra', 'inicio']),
            ]),

            $this->flow('menu', 'Respuestas del menú', 'Opciones 2 a 6 del menú principal.', [
                $this->client('2'),
                $this->bot('La rifa '.self::RAFFLE." tiene 640 número(s) disponibles.\n\nSi deseas comprar, escribe COMPRAR. Para ver todas las opciones, escribe MENU."),
                $this->client('3'),
                $this->bot("Estas son tus compras:\n\n• ".self::RAFFLE."\n  Números: 315, 482\n  Estado: ".BotMessages::purchaseStatusText('paid')."\n\nEscribe MENU para ver las opciones."),
                $this->client('4'),
                $this->bot('Estado actual de '.self::RAFFLE.":\n- Vendidos: 360\n- Disponibles: 640\n- ".$this->messages->formatLotteryReference($raffle)."\n- Fecha: ".$this->messages->formatRaffleDrawDate($raffle)),
                $this->client('5'),
                $this->bot($this->content->byIntent('upcoming_raffles', [], 'Pronto compartiremos las próximas rifas disponibles. Escribe MENU para volver.')
                    ."\n\nRifas activas actuales:\n- ".self::RAFFLE.': '.$this->messages->formatRaffleDrawDate($raffle).' | '.$this->messages->formatLotteryReference($raffle)),
                $this->client('6'),
                $this->bot($this->messages->renderConditions()),
            ]),

            $this->flow('ayuda', 'Ayuda y asesor', 'Opción 7, o cuando piden una persona.', [
                $this->client('Ayuda'),
                $this->bot($this->messages->renderHelp(), ['ayuda', 'menu', 'ayuda'], [['1 Condiciones', 'menu'], ['2 Métodos de pago', 'ayuda'], ['3 Estado de mis compras', 'menu'], ['4 Hablar con un asesor', 'ayuda']]),
                $this->client('Métodos de pago'),
                $this->bot($this->content->byIntent('payment_methods', [], 'Puedes pagar usando los métodos habilitados por la empresa. Te enviaremos las instrucciones exactas dentro del flujo de compra.')."\n\n- Nequi: 300 000 0000"),
                $this->note('También funciona si el cliente escribe ASESOR en cualquier momento:'),
                $this->client('ASESOR'),
                $this->bot($this->content->byKey('system.handoff.requested', [], self::HANDOFF)),
                $this->client('¿Hay alguien?'),
                $this->bot("Tu mensaje quedó registrado y un asesor te responderá por este chat lo antes posible.\n\nSi prefieres volver a las opciones automáticas, escribe MENU."),
                $this->note('El asesor responde desde el panel. Cuando devuelve el chat al bot:'),
                $this->bot($this->content->byKey('system.handoff.released', [], 'Gracias por escribirnos. Te devolvemos al asistente automático; escribe MENU cuando quieras ver las opciones.')),
            ]),

            $this->flow('no-entiende', 'Cuando el bot no entiende', 'Audios, fotos o respuestas que no esperaba.', [
                $this->client('Nota de voz', 'audio'),
                $this->bot('Recibimos tu audio, pero por ahora solo puedo leer mensajes de texto. '.self::HINT),
                $this->client('Foto sin estar pagando', 'image'),
                $this->bot('Recibimos tu archivo, pero ahora mismo no estamos esperando un comprobante de pago. '.self::HINT),
                $this->note('Si está escogiendo la cantidad y escribe letras:'),
                $this->client('varios'),
                $this->bot("Responde con una cantidad válida en números.\n\nEjemplo: 2"),
                $this->note('Si debe enviar el comprobante y escribe otra cosa:'),
                $this->client('ya casi pago'),
                $this->bot($this->messages->renderPaymentWaitingReminder($purchase), ['ayuda', 'inicio']),
            ]),

            $this->flow('avisos', 'Avisos del sorteo', 'Mensajes que el equipo envía desde el panel.', [
                $this->note('Antes del sorteo, a quienes compraron:'),
                $this->bot($this->template('raffle_draw_reminder', 'Hola {customer_name}, te recordamos que {raffle_title} se juega el {draw_date} a las {draw_time}. Conserva tu boleto {ticket_code} y sigue el resultado oficial por este medio.')),
                $this->note('Al ganador:'),
                $this->bot($this->template('raffle_winner_notification', 'Hola {customer_name}, felicitaciones. En la rifa {raffle_title} tu número {winning_number} resultó ganador. Tu boleto es el {ticket_code} y puedes verlo aquí: {ticket_url} Pronto te contactaremos para coordinar la entrega del premio.')),
                $this->note('Cuando hay una rifa nueva:'),
                $this->bot($this->template('upcoming_raffle_announcement', 'Hola {customer_name}, ya está disponible la nueva rifa {raffle_title} de Mega Elite. El sorteo será el {draw_date} a las {draw_time}. Responde MENU para elegir tus números.')),
            ]),
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $steps
     * @return array{id: string, title: string, summary: string, steps: list<array<string, mixed>>}
     */
    protected function flow(string $id, string $title, string $summary, array $steps): array
    {
        return [
            'id' => $id,
            'title' => $title,
            'summary' => $summary,
            'steps' => collect($steps)
                ->values()
                ->map(fn (array $step, int $index): array => ['id' => $id.'-'.($index + 1)] + $step)
                ->all(),
        ];
    }

    /**
     * @param  list<string|null>  $buttonTargets  flujo al que lleva cada botón, en orden
     * @param  list<array{0: string, 1: string|null}>  $paths  respuestas escritas y a dónde llevan
     * @return array<string, mixed>
     */
    protected function bot(WhatsAppReply|string $reply, array $buttonTargets = [], array $paths = [], ?string $media = null): array
    {
        $buttons = $reply instanceof WhatsAppReply ? $reply->buttons : [];

        return $this->step('bot', $reply instanceof WhatsAppReply ? $reply->body : $reply, $media, array_map(
            fn (array $button, int $i): array => ['title' => $button['title'], 'to' => $buttonTargets[$i] ?? null],
            $buttons,
            array_keys($buttons),
        ), $paths);
    }

    /**
     * @return array<string, mixed>
     */
    protected function client(string $text, ?string $media = null): array
    {
        return $this->step('client', $text, $media);
    }

    /**
     * @param  list<array{0: string, 1: string|null}>  $paths
     * @return array<string, mixed>
     */
    protected function note(string $text, array $paths = []): array
    {
        return $this->step('note', $text, null, [], $paths);
    }

    /**
     * @param  list<array{title: string, to: string|null}>  $buttons
     * @param  list<array{0: string, 1: string|null}>  $paths
     * @return array<string, mixed>
     */
    protected function step(string $from, string $text, ?string $media = null, array $buttons = [], array $paths = []): array
    {
        return [
            'from' => $from,
            'text' => $text,
            'media' => $media,
            'buttons' => $buttons,
            'paths' => array_map(fn (array $path): array => ['when' => $path[0], 'to' => $path[1]], $paths),
            'comments' => [],
        ];
    }

    protected function template(string $intent, string $fallback): string
    {
        $values = [
            'customer_name' => 'Ana',
            'raffle_title' => self::RAFFLE,
            'ticket_code' => 'ME-000123',
            'reason' => 'La imagen está borrosa y no se ve el valor.',
            'ticket_url' => url('/boleto/ejemplo'),
            'winning_number' => '315',
            'draw_date' => '2027-01-29',
            'draw_time' => '22:30',
            'reservation_expires_at' => '2027-01-10 15:30',
        ];
        $text = $this->content->byIntent($intent, $values, $fallback);

        foreach ($values as $key => $value) {
            $text = str_replace('{'.$key.'}', $value, $text);
        }

        return $text;
    }

    protected function sampleRaffle(string $title = self::RAFFLE, int $price = 5000): Raffle
    {
        return (new Raffle)->forceFill([
            'title' => $title,
            'slug' => 'ejemplo',
            'price_per_number' => $price,
            'min_numbers_per_purchase' => 2,
            'reservation_timeout_minutes' => 15,
            'lottery_name' => 'Lotería de Medellín',
            'draw_date' => '2027-01-29',
            'draw_time' => '22:30',
        ]);
    }

    protected function samplePurchase(Raffle $raffle): Purchase
    {
        $purchase = (new Purchase)->forceFill([
            'total_amount' => 10000,
            'payment_instructions_snapshot' => [[
                'name' => 'Nequi',
                'account_holder' => 'Mega Elite',
                'account_reference' => '300 000 0000',
                'instructions' => 'Envía el valor exacto desde tu app.',
            ]],
        ]);
        $purchase->setRelation('raffle', $raffle);
        $purchase->setRelation('numbers', new Collection([
            (new PurchaseNumber)->forceFill(['number' => '315']),
            (new PurchaseNumber)->forceFill(['number' => '482']),
        ]));

        return $purchase;
    }
}
