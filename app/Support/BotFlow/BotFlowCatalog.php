<?php

namespace App\Support\BotFlow;

use App\Actions\Content\ResolvePublishedContentAction;
use App\Actions\WhatsApp\Bot\BotMessages;
use App\Actions\WhatsApp\SendPurchasePaidWhatsappNotificationAction;
use App\Models\Purchase;
use App\Models\PurchaseNumber;
use App\Models\Raffle;
use App\Models\RaffleInterest;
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

    private const HANDOFF = "Listo, *un asesor te atenderá* por este chat lo antes posible.\n\nMientras tanto el asistente automático queda en pausa. Si prefieres volver a las opciones automáticas, escribe *MENU*.";

    private const HINT = 'Escríbeme lo que necesitas, escribe *MENU* para ver las opciones o *ASESOR* para hablar con una persona.';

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
        $approved = SendPurchasePaidWhatsappNotificationAction::reply(
            $this->template('payment_approved_ticket', 'Hola {customer_name}, tu pago para la rifa {raffle_title} fue *exitoso*. Tu boleto es el *{ticket_code}*.'),
            url('/boleto/ejemplo'),
        );
        $chooseMode = $this->messages->renderChooseMode($raffle, 2);

        $this->messages->setGreeting(true);
        $upcoming = WhatsAppReply::make(
            'La próxima rifa: *Casco KYT*.'."\nSi quieres obtener un *descuento del ".RaffleInterest::DISCOUNT_PERCENT.'%*, toca el botón para registrarte.',
            [['id' => 'raffle_interest', 'title' => 'Registrarme'], BotMessages::MENU_BUTTON],
        );
        $menuPaths = [
            ['1 Comprar boletos', 'compra'], ['2 Elegir mis números', 'compra'], ['3 Mis compras', 'menu'],
            ['4 Fecha del sorteo', 'menu'], ['5 Próxima rifa', 'proxima'], ['6 Términos y datos', 'menu'], ['7 Ayuda', 'ayuda'],
        ];

        return [
            $this->flow('inicio', 'Saludo y menú', 'Lo primero que ve quien escribe.', [
                $this->client('Hola'),
                $this->bot($this->messages->renderWelcome(), ['compra', 'inicio']),
                $this->client('Menú'),
                $this->bot($this->messages->renderMainMenu(), ['compra', 'menu', 'ayuda'], $menuPaths),
                $this->note('El saludo completo sale al empezar la conversación o después de 6 horas sin hablar. El menú también sale si el cliente escribe MENU en cualquier momento.'),
            ]),

            $this->flow('compra', 'Compra de boletos', 'Desde la cantidad hasta apartar los números.', [
                $this->client('Comprar boletos'),
                $this->note('Si hay una sola rifa a la venta, va directo a la cantidad.', [['Hay varias rifas', 'varias-rifas']]),
                $this->bot($this->messages->renderQuantityPrompt($raffle)),
                $this->note('Los tres botones empiezan en el mínimo de la rifa. Para más, el cliente escribe la cantidad: debe ser mayor que 0 y no pasar del máximo.'),
                $this->client('2'),
                $this->bot($chooseMode),
                $this->bot($chooseMode->followUp, ['compra-aleatoria']),
                $this->note('"Elegir yo" abre la página de una vez. El cliente escoge, confirma, y el bot le escribe en el chat:'),
                $this->bot($this->messages->renderReservationConfirmation($purchase)),
                $this->note('Desde aquí corre el tiempo de la reserva. Todavía no se le han pedido datos.', [['Envía el comprobante', 'pago'], ['Se acaba el tiempo', 'vencida']]),
            ]),

            $this->flow('compra-aleatoria', 'Números al azar', 'El bot escoge los números.', [
                $this->client('Aleatorio'),
                $this->bot($this->messages->renderReservationConfirmation($purchase)),
                $this->note('Sigue igual que la compra con números elegidos.', [['Envía el comprobante', 'pago'], ['Se acaba el tiempo', 'vencida']]),
            ]),

            $this->flow('varias-rifas', 'Compra con varias rifas activas', 'Cuando hay más de una rifa a la venta.', [
                $this->client('Comprar boletos'),
                $this->bot($this->messages->renderRaffleOptions(new Collection([$raffle, $this->sampleRaffle('Casco KYT', 10000)])), ['varias-rifas', 'varias-rifas']),
                $this->client('1. Moto Pulsar NS200'),
                $this->bot($this->messages->renderQuantityPrompt($raffle), [], [['Escribe la cantidad', 'compra']]),
            ]),

            $this->flow('pago', 'Pago y boleto', 'Comprobante, revisión y aprobación.', [
                $this->client('Foto del comprobante', 'image'),
                $this->bot($this->messages->renderProofReceived()."\n\n".$this->messages->renderReplaceHint()),
                $this->note('Si es su primera compra, aquí se le pide el nombre para el boleto.', [['Primera compra', 'datos']]),
                $this->note('El equipo revisa el comprobante en el panel.', [['Lo aprueba', 'pago'], ['Lo rechaza', 'rechazado'], ['El cliente lo cambia', 'reemplazo']]),
                $this->bot($approved),
                $this->bot($approved->followUp, ['menu', 'inicio']),
                $this->note('"Ver boleto" abre la página del boleto de una vez. Si más adelante lo pide por el chat:'),
                $this->client('VER BOLETO'),
                $this->bot(WhatsAppReply::link("Este es tu boleto:\n\n• ".self::RAFFLE."\n  Boleto: *ME-000123*\n  Números: 315, 482", 'Ver boleto', url('/boleto/ejemplo'))),
            ]),

            $this->flow('datos', 'Datos para el boleto', 'Solo la primera vez, y con el comprobante ya recibido.', [
                $this->client('Foto del comprobante', 'image'),
                $this->bot($this->messages->renderProofReceived()."\n\n".$this->messages->renderCollectNamePrompt()),
                $this->client('Ana Pérez'),
                $this->bot("Gracias, Ana Pérez. Tu compra está *en revisión*. Te enviaremos el boleto por este chat.\n\n".$this->messages->renderReplaceHint()),
                $this->note('La autorización de datos va en el mensaje de la reserva: queda guardado ese mensaje, su respuesta, la fecha y la hora. Si no responde, sus números siguen a salvo y se le pide el nombre otra vez al aprobar el pago.', [['Sigue', 'pago']]),
                $this->note('Si prefiere no darlo:'),
                $this->client('No acepto'),
                $this->bot($this->messages->renderWelcome('Entendido, no pediremos más datos. Tu compra sigue igual. Si tienes dudas, escribe *ASESOR*.'), ['compra', 'inicio']),
            ]),

            $this->flow('reemplazo', 'Cambiar el comprobante', 'Antes de que el equipo lo revise.', [
                $this->client('REEMPLAZAR'),
                $this->bot('Listo. Envía la *nueva foto o PDF* del comprobante en el siguiente mensaje para reemplazar el comprobante actual.'),
                $this->client('Foto del nuevo comprobante', 'image'),
                $this->bot('Hemos *reemplazado tu comprobante* y la compra sigue *en revisión*. Te avisaremos cuando tengamos una respuesta.'),
            ]),

            $this->flow('rechazado', 'Pago rechazado', 'El comprobante no sirvió.', [
                $this->note('Al rechazar el pago, el equipo escribe el motivo en el panel y el bot le avisa al cliente:'),
                $this->bot($this->template('payment_rejected', "Hola {customer_name}, revisamos tu comprobante para la rifa {raffle_title} y *no pudimos verificar el pago*.\n\n*Motivo:* {reason}\n\nEnvía una *foto o PDF* del nuevo comprobante por este chat lo antes posible para conservar tus números.")),
                $this->note('Si el cliente escribe otra cosa en lugar de enviar el comprobante:'),
                $this->client('Hola'),
                $this->bot($this->messages->renderPaymentWaitingReminder($purchase, 'Lo siento, *no pude verificar tu pago*. Envía una *foto o PDF* del nuevo comprobante para continuar.'), ['ayuda', 'inicio']),
                $this->client('Foto del nuevo comprobante', 'image'),
                $this->note('La compra vuelve a revisión.', [['Sigue', 'pago']]),
            ]),

            $this->flow('vencida', 'Se vence la reserva', 'No envió el comprobante a tiempo.', [
                $this->note('Unos 5 minutos antes de que se acabe el tiempo:'),
                $this->bot($this->template('purchase_payment_reminder', 'Hola {customer_name}, tu compra en {raffle_title} sigue *pendiente de pago*. Si deseas conservar tus números, comparte tu comprobante por este chat antes de *{reservation_expires_at}*.')),
                $this->note('Si no llega el comprobante, los números quedan libres y el bot escribe:'),
                $this->bot(WhatsAppReply::make(
                    $this->template('purchase_expired', 'Hola {customer_name}, tu reserva para {raffle_title} *venció* y tus números fueron liberados. Si quieres participar de nuevo, escribe *COMPRAR* o toca el botón para continuar.'),
                    [['id' => 'expired_new_purchase', 'title' => 'Comprar de nuevo'], ['id' => 'expired_menu', 'title' => 'Menú']],
                ), ['compra', 'inicio']),
            ]),

            $this->flow('menu', 'Respuestas del menú', 'Opciones 3, 4 y 6 del menú.', [
                $this->client('3'),
                $this->bot(WhatsAppReply::make(
                    "Estas son tus compras:\n\n• ".BotMessages::bold(self::RAFFLE)."\n  Números: 315, 482\n  Estado: ".BotMessages::bold(BotMessages::purchaseStatusText('paid')),
                    [['id' => 'view_ticket', 'title' => 'Ver boleto'], BotMessages::MENU_BUTTON],
                ), ['pago', 'inicio']),
                $this->client('4'),
                $this->bot(WhatsAppReply::make(
                    'Estado actual de '.BotMessages::bold(self::RAFFLE).":\n\n- ".$this->messages->formatLotteryReference($raffle)."\n- Fecha: ".BotMessages::bold($this->messages->formatRaffleDrawDate($raffle)),
                    [BotMessages::BUY_BUTTON, BotMessages::MENU_BUTTON],
                ), ['compra', 'inicio']),
                $this->client('6'),
                $this->bot($this->messages->renderLegal()),
                $this->note('WhatsApp permite un solo botón con enlace por mensaje: este abre una página con los dos documentos.'),
            ]),

            $this->flow('proxima', 'Registro para la próxima rifa', 'Opción 5 del menú.', [
                $this->client('5'),
                $this->bot($upcoming, ['proxima', 'inicio']),
                $this->client('Registrarme'),
                $this->note('Si ya dio su nombre en otra compra, este paso se salta. El teléfono es el de su WhatsApp:'),
                $this->bot("Para registrarte, responde con tu *nombre completo*, como aparece en tu cédula.\n\n".BotMessages::DATA_CONSENT_NOTICE),
                $this->client('Ana Pérez'),
                $this->bot(WhatsAppReply::make(
                    'Listo, Ana Pérez. Quedaste *en la lista* para Casco KYT. Te avisaremos por este chat.',
                    [BotMessages::BUY_BUTTON, BotMessages::MENU_BUTTON],
                ), ['compra', 'inicio']),
                $this->note('Por ahora solo guarda los datos para consultarlos y descargarlos en el panel.'),
            ]),

            $this->flow('ayuda', 'Ayuda y asesor', 'Opción 7, o cuando piden una persona.', [
                $this->client('Ayuda'),
                $this->bot($this->messages->renderHelp(), ['ayuda', 'menu', 'ayuda']),
                $this->client('Métodos de pago'),
                $this->bot($this->content->byIntent('payment_methods', [], 'Puedes pagar usando los métodos habilitados por la empresa. Te enviaremos las instrucciones exactas dentro del flujo de compra.')."\n\n- Nequi: *300 000 0000*"),
                $this->note('También funciona si el cliente escribe ASESOR en cualquier momento:'),
                $this->client('ASESOR'),
                $this->bot($this->content->byKey('system.handoff.requested', [], self::HANDOFF)),
                $this->client('¿Hay alguien?'),
                $this->bot("Tu mensaje quedó registrado y *un asesor te responderá* por este chat lo antes posible.\n\nSi prefieres volver a las opciones automáticas, escribe *MENU*."),
                $this->note('El asesor responde desde el panel. Cuando devuelve el chat al bot:'),
                $this->bot($this->content->byKey('system.handoff.released', [], 'Gracias por escribirnos. Te devolvemos al asistente automático; escribe *MENU* cuando quieras ver las opciones.')),
            ]),

            $this->flow('no-entiende', 'Cuando el bot no entiende', 'Audios, fotos o respuestas que no esperaba.', [
                $this->client('asdf'),
                $this->bot($this->messages->renderWelcome(BotMessages::NOT_UNDERSTOOD), ['compra', 'inicio']),
                $this->client('Nota de voz', 'audio'),
                $this->bot('Recibimos tu audio, pero por ahora solo puedo leer mensajes de texto. '.self::HINT),
                $this->client('Foto sin estar pagando', 'image'),
                $this->bot('Recibimos tu archivo, pero ahora mismo no estamos esperando un comprobante de pago. '.self::HINT),
                $this->note('Si está escogiendo la cantidad y escribe letras, 0 o un número negativo:'),
                $this->client('varios'),
                $this->bot($this->messages->withQuantityButtons($raffle, 'Escribe una cantidad válida en números, *mayor que 0*. ¿Cuántos números quieres?')),
                $this->note('Si debe enviar el comprobante y escribe otra cosa, se le recuerda el pago y no se le ofrece otra compra:'),
                $this->client('ya casi pago'),
                $this->bot($this->messages->renderPaymentWaitingReminder($purchase), ['ayuda', 'inicio']),
            ]),

            $this->flow('avisos', 'Avisos del sorteo', 'Mensajes que el equipo envía desde el panel.', [
                $this->note('Antes del sorteo, a quienes compraron:'),
                $this->bot($this->template('raffle_draw_reminder', 'Hola {customer_name}, te recordamos que {raffle_title} se juega el *{draw_date} a las {draw_time}*. Conserva tu boleto *{ticket_code}* y sigue el resultado oficial por este medio.')),
                $this->note('Al ganador:'),
                $this->bot($this->template('raffle_winner_notification', 'Hola {customer_name}, *felicitaciones*. En la rifa {raffle_title} tu número *{winning_number}* resultó *ganador*. Tu boleto es el *{ticket_code}* y puedes verlo aquí: {ticket_url} Pronto te contactaremos para coordinar la entrega del premio.')),
                $this->note('Cuando hay una rifa nueva:'),
                $this->bot(WhatsAppReply::make(
                    $this->template('upcoming_raffle_announcement', 'Hola {customer_name}, ya está disponible la nueva rifa *{raffle_title}*. El sorteo será el *{draw_date} a las {draw_time}*. Toca el botón para participar.'),
                    [['id' => 'start_purchase', 'title' => 'Comprar']],
                ), ['compra']),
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
        $buttons = $reply instanceof WhatsAppReply ? ($reply->link !== null ? [$reply->link] : $reply->buttons) : [];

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
            'draw_date' => '29 de enero de 2027',
            'draw_time' => '10:30 PM',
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
            'min_numbers_per_purchase' => 1,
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
