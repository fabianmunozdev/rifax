<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const KEY = 'template.payment.rejected';

    public function up(): void
    {
        DB::table('content_entries')->insertOrIgnore([
            'key' => self::KEY,
            'locale' => 'es',
            'channel' => 'whatsapp',
            'type' => 'template_bridge',
            'title' => 'Pago rechazado',
            'category' => 'payments',
            'status' => 'published',
            'trigger_intent' => 'payment_rejected',
            'body_text' => "Hola {customer_name}, revisamos tu comprobante para la rifa {raffle_title} y no pudimos aprobar el pago.\n\nMotivo: {reason}\n\nEnvía una foto o PDF del nuevo comprobante por este chat lo antes posible para conservar tus números.",
            'variables_json' => json_encode([
                'template_name' => 'payment_rejected',
                'language' => 'es',
                'body_parameters' => ['customer_name', 'raffle_title', 'reason'],
            ]),
            'priority' => 120,
            'is_ai_eligible' => false,
            'notes' => 'Aviso al cliente cuando se rechaza su comprobante. Pasadas 24 horas sin escribir, sale por la plantilla de Meta.',
            'published_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::table('content_entries')->where('key', self::KEY)->delete();
    }
};
