<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const OLD_WELCOME = 'Hola, soy el asistente de Mega Elite. Responde con la opción que necesitas o usa los botones de abajo.';

    private const NEW_WELCOME = 'Hola, soy el asistente de Mega Elite. Elige una opción:';

    /** Plantillas nuevas de Meta, con botón y sin enlaces a la vista. */
    private const TEMPLATES = [
        'template.payment.approved.ticket' => [
            'old' => [
                'name' => 'payment_approved_ticket',
                'parameters' => ['customer_name', 'raffle_title', 'ticket_code', 'ticket_url'],
                'body' => 'Hola {customer_name}, tu pago para la rifa {raffle_title} fue aprobado. Tu boleto es el {ticket_code} y puedes verlo aquí: {ticket_url} Gracias por participar.',
            ],
            'new' => [
                'name' => 'payment_approved_ticket_v2',
                'parameters' => ['customer_name', 'raffle_title', 'ticket_code'],
                'body' => 'Hola {customer_name}, tu pago para la rifa {raffle_title} fue exitoso. Tu boleto es el {ticket_code}.',
            ],
        ],
        'template.upcoming.raffle.announcement' => [
            'old' => [
                'name' => 'upcoming_raffle_announcement',
                'parameters' => ['customer_name', 'raffle_title', 'draw_date', 'draw_time'],
                'body' => 'Hola {customer_name}, ya está disponible la nueva rifa {raffle_title} de Mega Elite. El sorteo será el {draw_date} a las {draw_time}. Responde MENU para elegir tus números.',
            ],
            'new' => [
                'name' => 'upcoming_raffle_announcement_v2',
                'parameters' => ['customer_name', 'raffle_title', 'draw_date', 'draw_time'],
                'body' => 'Hola {customer_name}, ya está disponible la nueva rifa {raffle_title} de Mega Elite. El sorteo será el {draw_date} a las {draw_time}. Toca el botón para participar.',
            ],
        ],
        'template.payment.rejected' => [
            'old' => [
                'name' => 'payment_rejected',
                'parameters' => ['customer_name', 'raffle_title', 'reason'],
                'body' => "Hola {customer_name}, revisamos tu comprobante para la rifa {raffle_title} y no pudimos aprobar el pago.\n\nMotivo: {reason}\n\nEnvía una foto o PDF del nuevo comprobante por este chat lo antes posible para conservar tus números.",
            ],
            'new' => [
                'name' => 'payment_rejected',
                'parameters' => ['customer_name', 'raffle_title', 'reason'],
                'body' => "Hola {customer_name}, revisamos tu comprobante para la rifa {raffle_title} y no pudimos verificar el pago.\n\nMotivo: {reason}\n\nEnvía una foto o PDF del nuevo comprobante por este chat lo antes posible para conservar tus números.",
            ],
        ],
    ];

    public function up(): void
    {
        $this->apply(self::OLD_WELCOME, self::NEW_WELCOME, 'old', 'new');
    }

    public function down(): void
    {
        $this->apply(self::NEW_WELCOME, self::OLD_WELCOME, 'new', 'old');
    }

    private function apply(string $oldWelcome, string $newWelcome, string $from, string $to): void
    {
        // Solo si nadie cambió el texto en el panel.
        DB::table('content_entries')
            ->where('key', 'system.menu.welcome')
            ->where('body_text', $oldWelcome)
            ->update(['body_text' => $newWelcome, 'updated_at' => now()]);

        foreach (self::TEMPLATES as $key => $versions) {
            DB::table('content_entries')
                ->where('key', $key)
                ->where('body_text', $versions[$from]['body'])
                ->update([
                    'body_text' => $versions[$to]['body'],
                    'variables_json' => json_encode([
                        'language' => 'es',
                        'template_name' => $versions[$to]['name'],
                        'body_parameters' => $versions[$to]['parameters'],
                    ]),
                    'updated_at' => now(),
                ]);
        }
    }
};
