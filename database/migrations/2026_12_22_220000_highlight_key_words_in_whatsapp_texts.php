<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Negritas de WhatsApp en los textos guardados en administración. Solo cambia
 * las frases originales: un texto que el equipo ya reescribió queda como está.
 */
return new class extends Migration
{
    private const PHRASES = [
        'payment_approved_ticket' => [
            'fue exitoso.' => 'fue *exitoso*.',
            'Tu boleto es el {ticket_code}.' => 'Tu boleto es el *{ticket_code}*.',
        ],
        'payment_rejected' => [
            'no pudimos verificar el pago.' => '*no pudimos verificar el pago*.',
            'Motivo: {reason}' => '*Motivo:* {reason}',
            'Envía una foto o PDF del' => 'Envía una *foto o PDF* del',
        ],
        'purchase_payment_reminder' => [
            'sigue pendiente de pago.' => 'sigue *pendiente de pago*.',
            'antes del {reservation_expires_at}' => 'antes del *{reservation_expires_at}*',
        ],
        'raffle_draw_reminder' => [
            'se realiza el {draw_date} a las {draw_time}.' => 'se realiza el *{draw_date} a las {draw_time}*.',
            'Tu boleto es el {ticket_code}.' => 'Tu boleto es el *{ticket_code}*.',
        ],
        'raffle_winner_notification' => [
            ', felicitaciones.' => ', *felicitaciones*.',
            'tu número {winning_number} resultó ganador.' => 'tu número *{winning_number}* resultó *ganador*.',
            'Tu boleto es el {ticket_code} y' => 'Tu boleto es el *{ticket_code}* y',
        ],
        'upcoming_raffle_announcement' => [
            'la nueva rifa {raffle_title}' => 'la nueva rifa *{raffle_title}*',
            'El sorteo será el {draw_date} a las {draw_time}.' => 'El sorteo será el *{draw_date} a las {draw_time}*.',
        ],
        'main_menu' => [
            'el asistente de Mega Elite.' => 'el asistente de *Mega Elite*.',
        ],
    ];

    public function up(): void
    {
        $this->replace(fn (array $phrases): array => $phrases);
    }

    public function down(): void
    {
        $this->replace(fn (array $phrases): array => array_flip($phrases));
    }

    private function replace(Closure $direction): void
    {
        foreach (self::PHRASES as $intent => $phrases) {
            $entries = DB::table('content_entries')
                ->where('channel', 'whatsapp')
                ->where('trigger_intent', $intent)
                ->get(['id', 'body_text']);

            foreach ($entries as $entry) {
                $body = strtr((string) $entry->body_text, $direction($phrases));

                if ($body !== $entry->body_text) {
                    DB::table('content_entries')->where('id', $entry->id)->update(['body_text' => $body, 'updated_at' => now()]);
                }
            }
        }
    }
};
