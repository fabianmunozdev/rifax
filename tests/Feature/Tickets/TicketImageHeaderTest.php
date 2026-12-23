<?php

namespace Tests\Feature\Tickets;

use App\Actions\Tickets\RenderTicketAssetsAction;
use App\Models\CompanySetting;
use App\Models\Customer;
use App\Models\Purchase;
use App\Models\Raffle;
use App\Models\Ticket;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use ReflectionMethod;
use Tests\TestCase;

class TicketImageHeaderTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_header_shows_the_configured_logo_and_lottery(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('logos/marca.svg', '<svg xmlns="http://www.w3.org/2000/svg"/>');

        $html = $this->ticketHtml(new CompanySetting(['trade_name' => 'Mega Elite', 'logo_path' => 'logos/marca.svg']));

        $this->assertStringContainsString('class="brand-logo" src="data:image/svg+xml;base64,', $html);
        $this->assertStringNotContainsString('class="crest"', $html);
        $this->assertStringNotContainsString('Ganador según resultado oficial', $html);
        $this->assertMatchesRegularExpression(
            '/prize-prize">Casco KYT<.*prize-sub">Juega con las 2 últimas cifras<.*prize-lottery">Lotería de Medellín - Sorteo: 2123</s',
            $html,
        );
        $this->assertStringContainsString('<div class="info-value">Lotería de Medellín</div>', $html);

        foreach (['Serie', 'Boleta', 'Valor', 'QR', 'https://example.test/boleto'] as $removed) {
            $this->assertStringNotContainsString($removed, strip_tags((string) preg_replace('/<style>.*?<\/style>/s', '', $html)));
        }
        $this->assertStringContainsString('Código del boleto: <strong>TK-1</strong>', $html);
    }

    public function test_without_a_logo_file_it_keeps_the_initial(): void
    {
        Storage::fake('public');

        $html = $this->ticketHtml(new CompanySetting(['trade_name' => 'Mega Elite', 'logo_path' => 'logos/no-existe.svg']));

        $this->assertStringContainsString('class="crest"', $html);
        $this->assertStringNotContainsString('class="brand-logo"', $html);
    }

    private function ticketHtml(CompanySetting $company): string
    {
        $raffle = Raffle::factory()->published()->create([
            'title' => 'Casco KYT',
            'lottery_text' => 'Juega con las 2 últimas cifras',
            'lottery_name' => 'Lotería de Medellín',
            'lottery_draw_number' => '2123',
        ]);
        $customer = Customer::factory()->create();
        $purchase = Purchase::factory()->for($raffle)->for($customer)->create(['raffle_title_snapshot' => 'Casco KYT']);
        $ticket = new Ticket(['code' => 'TK-1', 'verification_token' => 'abc', 'public_url' => 'https://example.test/boleto/abc', 'generated_at' => now()]);

        $payload = (new ReflectionMethod(RenderTicketAssetsAction::class, 'buildPayload'))
            ->invoke(app(RenderTicketAssetsAction::class), $ticket, $company, $raffle, $customer, $purchase, collect(['34']));

        return view('tickets.render', $payload)->render();
    }
}
