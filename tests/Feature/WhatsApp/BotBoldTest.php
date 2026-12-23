<?php

namespace Tests\Feature\WhatsApp;

use App\Actions\WhatsApp\Bot\BotMessages;
use App\Support\BotFlow\BotFlowCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BotBoldTest extends TestCase
{
    use RefreshDatabase;

    public function test_no_bot_message_is_entirely_bold_and_every_mark_is_closed(): void
    {
        foreach (app(BotFlowCatalog::class)->flows() as $flow) {
            foreach (collect($flow['steps'])->where('from', 'bot') as $step) {
                $plain = trim((string) preg_replace('/\*[^*\n]+\*/u', '', $step['text']));

                $this->assertMatchesRegularExpression('/\p{L}/u', $plain, 'Todo en negrita: '.$step['text']);
                $this->assertStringNotContainsString('*', $plain, 'Negrita sin cerrar: '.$step['text']);
            }
        }
    }

    public function test_the_approved_payment_highlights_the_result(): void
    {
        $texts = collect(app(BotFlowCatalog::class)->flows())->firstWhere('id', 'pago')['steps'];

        $this->assertStringContainsString('fue *exitoso*. Tu boleto es el *ME-000123*.', collect($texts)->pluck('text')->implode("\n"));
    }

    public function test_bold_ignores_empty_values_and_inner_marks(): void
    {
        $this->assertSame('', BotMessages::bold(' '));
        $this->assertSame('*Rifa 2x1*', BotMessages::bold('Rifa *2x1*'));
    }
}
