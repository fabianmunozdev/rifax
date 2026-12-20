<?php

namespace Tests\Feature\WhatsApp;

use App\Actions\Payments\ApprovePaymentAction;
use App\Actions\Purchases\ExpireReservationAction;
use App\Actions\Tickets\GenerateTicketForPurchaseAction;
use App\Actions\Tickets\RegenerateTicketAssetsAction;
use App\Filament\Resources\PurchaseAttempts\Pages\ListPurchaseAttempts;
use App\Filament\Resources\RaffleInterests\Pages\ListRaffleInterests;
use App\Filament\Support\CsvDownload;
use App\Models\ConversationState;
use App\Models\Customer;
use App\Models\PrivacyConsent;
use App\Models\Purchase;
use App\Models\PurchaseAttempt;
use App\Models\Raffle;
use App\Models\RaffleInterest;
use App\Models\RaffleNumber;
use App\Models\Ticket;
use App\Models\User;
use App\Models\WhatsappMessage;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Compra sin fricción: primero se aparta y se paga; los datos se piden con el comprobante ya recibido.
 */
class ShortPurchaseFlowTest extends TestCase
{
    use RefreshDatabase;

    protected Raffle $raffle;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.whatsapp.webhook_app_secret', 'rifax-test-app-secret');
        config()->set('services.whatsapp.send_enabled', false);

        $this->raffle = Raffle::factory()->published()->create(['title' => 'Casco KYT', 'number_digits' => 2, 'max_numbers_per_customer' => 5]);
        foreach (range(1, 8) as $number) {
            RaffleNumber::factory()->for($this->raffle)->create(['number' => '0'.$number, 'status' => 'available']);
        }

        // El boleto se dibuja con Chrome, que no hace falta aquí.
        $this->mock(GenerateTicketForPurchaseAction::class)->shouldReceive('execute')
            ->andReturnUsing(fn (Purchase $purchase): Ticket => Ticket::query()->firstOrCreate(['purchase_id' => $purchase->id], [
                'code' => 'ME-'.$purchase->id,
                'verification_token' => str_repeat('t', 39).$purchase->id,
                'public_url' => 'https://rifax.test/boleto/'.$purchase->id,
                'image_path' => 'tickets/'.$purchase->id.'.png',
                'version' => 1,
                'generated_at' => now(),
            ]));
    }

    public function test_the_whole_purchase_of_a_new_customer(): void
    {
        $this->assertSame(['Comprar boletos', 'Menú'], $this->buttons($this->text('hola')));
        $this->assertSame(['1', '2', '3'], $this->buttons($this->tap('start_purchase')));
        $this->assertSame(['Elegir yo', 'Aleatorio'], $this->buttons($this->tap('qty_2')));

        $reserved = $this->tap('mode_random');
        $this->assertSame('purchase_payment_instructions', $reserved->json('responses.0.conversation_status'));
        $this->assertStringContainsString('menú, opción 6', $this->reply($reserved));
        $this->assertSame(0, PrivacyConsent::query()->count());

        $proof = $this->reply($this->photo());
        $this->assertStringContainsString('Hemos recibido tu comprobante', $proof);
        $this->assertStringContainsString('nombre y apellido', $proof);
        $this->assertSame('payment_submitted', Purchase::query()->sole()->status);

        $this->assertStringContainsString('cédula', $this->reply($this->text('Ana Pérez')));
        $done = $this->text('1.020.304.050');
        $this->assertStringContainsString('Gracias, Ana Pérez', $this->reply($done));
        $this->assertSame('purchase_under_review', $done->json('responses.0.conversation_status'));

        $customer = Customer::query()->sole();
        $this->assertSame(['Ana Pérez', '1020304050'], [$customer->name, $customer->document_number]);
        $this->assertSame(1, PrivacyConsent::query()->count());
        $this->assertSame(PurchaseAttempt::COMPLETED, PurchaseAttempt::query()->sole()->status);

        $this->approve();
        $notice = WhatsappMessage::query()->where('message_type', 'interactive')->latest('id')->first();
        $this->assertSame(['Ver boleto', 'Términos y datos', 'Menú'], array_column(data_get($notice->payload_json, 'interactive_buttons'), 'title'));
        $this->assertStringContainsString('fue exitoso', $notice->body_text);
        $this->assertStringNotContainsString('http', $notice->body_text);
        $document = WhatsappMessage::query()->where('message_type', 'document')->sole();
        $this->assertNull(data_get($document->payload_json, 'document.caption'));
    }

    public function test_the_quantity_buttons_start_at_the_minimum_of_the_raffle(): void
    {
        $this->raffle->forceFill(['min_numbers_per_purchase' => 3])->save();

        $prompt = $this->text('comprar');
        $this->assertSame(['3', '4', '5'], $this->buttons($prompt));
        $this->assertStringNotContainsString('escribe la cantidad', $this->reply($prompt));

        $refused = $this->text('2');
        $this->assertStringContainsString('La cantidad mínima para esta rifa es 3.', $this->reply($refused));
        $this->assertSame('purchase_enter_quantity', $refused->json('responses.0.conversation_status'));

        $this->assertSame('purchase_choose_mode', $this->text('4')->json('responses.0.conversation_status'));
    }

    public function test_wrong_quantities_are_refused(): void
    {
        $this->text('comprar');

        foreach (['0', '-3', '1.5', '1,5', 'varios', '99', '6'] as $text) {
            $response = $this->text($text);
            $this->assertSame('purchase_enter_quantity', $response->json('responses.0.conversation_status'), $text);
            $this->assertSame(['1', '2', '3'], $this->buttons($response), $text);
        }

        $this->text('quiero 4 boletas');
        $this->assertSame(4, ConversationState::query()->sole()->requested_quantity);
    }

    public function test_buttons_of_an_earlier_step_never_answer_another_question(): void
    {
        $this->text('comprar');
        $this->tap('qty_2');

        // Cambia de 2 a 3 tocando el mensaje anterior: antes "2" se leía como "Aleatorio" y reservaba.
        $this->tap('qty_2');
        $this->assertSame(0, Purchase::query()->count());
        $this->tap('qty_3');
        $this->assertSame(3, ConversationState::query()->sole()->requested_quantity);

        $this->text('comprar');
        $this->assertStringContainsString('Aún no tienes compras', $this->reply($this->tap('menu_3')));
        $this->assertNull(ConversationState::query()->sole()->requested_quantity);
        $this->tap('mode_random');
        $this->assertSame(0, Purchase::query()->count());
    }

    public function test_what_the_bot_does_not_understand_returns_to_the_first_step(): void
    {
        $this->text('hola');
        $response = $this->text('asdf');
        $this->assertStringContainsString('No entendí', $this->reply($response));
        $this->assertSame(['Comprar boletos', 'Menú'], $this->buttons($response));

        $this->reserve();
        $waiting = $this->text('asdf');
        $this->assertStringContainsString('esperando tu comprobante', $this->reply($waiting));
        $this->assertStringContainsString('esperando tu comprobante', $this->reply($this->text('comprar')));
        $this->assertNotContains('Comprar boletos', $this->buttons($waiting));
    }

    public function test_phrases_are_not_taken_as_a_name(): void
    {
        $this->reserve();
        $this->photo();

        foreach (['hola buenas', 'ya pagué', 'ok', 'gracias señor', '12345 678'] as $text) {
            $this->assertStringContainsString('nombre y apellido', $this->reply($this->text($text)), $text);
        }
        $this->assertSame(0, PrivacyConsent::query()->count());

        $this->text('Me llamo José Ñáñez');
        $this->assertSame('José Ñáñez', Customer::query()->sole()->name);
    }

    public function test_another_photo_while_giving_data_goes_to_the_same_payment(): void
    {
        $this->reserve();
        $this->photo();
        $reply = $this->reply($this->photo());

        $this->assertStringContainsString('Hemos reemplazado', $reply);
        $this->assertStringContainsString('nombre y apellido', $reply);
        $this->assertSame(1, Purchase::query()->sole()->payments()->count());

        $this->assertStringContainsString('Envía la nueva foto', $this->reply($this->text('REEMPLAZAR')));
    }

    public function test_a_customer_who_refuses_keeps_the_purchase_and_is_not_asked_again(): void
    {
        $this->reserve();
        $this->photo();
        $this->text('No acepto');

        $this->assertSame(PrivacyConsent::DECISION_REJECTED, PrivacyConsent::query()->sole()->decision);
        $this->assertSame('payment_submitted', Purchase::query()->sole()->status);

        $this->approve();
        $this->assertSame(1, WhatsappMessage::query()->where('message_type', 'document')->count());
    }

    public function test_missing_data_is_asked_again_on_approval_and_then_the_ticket_is_sent(): void
    {
        $this->mock(RegenerateTicketAssetsAction::class)->shouldReceive('execute')->once()->andReturnUsing(fn (Ticket $ticket) => $ticket);
        $this->reserve();
        $this->photo();
        $this->text('MENU');
        $this->approve();

        $ask = WhatsappMessage::query()->where('direction', 'outbound')->latest('id')->first();
        $this->assertStringContainsString('fue exitoso', $ask->body_text);
        $this->assertStringContainsString('nombre y apellido', $ask->body_text);
        $this->assertSame(0, WhatsappMessage::query()->where('message_type', 'document')->count());

        $this->text('Ana Pérez');
        $this->text('1020304050');

        $this->assertSame(1, WhatsappMessage::query()->where('message_type', 'document')->count());
        $this->assertSame('purchase_paid', ConversationState::query()->sole()->status);
    }

    public function test_customers_left_in_the_old_consent_step_can_buy(): void
    {
        $this->text('hola');
        ConversationState::query()->sole()->forceFill(['status' => 'onboarding_privacy_consent', 'metadata_json' => ['pending_action' => 'purchase_start']])->save();

        $this->assertSame('purchase_enter_quantity', $this->tap('privacy_accept')->json('responses.0.conversation_status'));
    }

    public function test_registration_for_the_next_raffle_only_stores_the_data(): void
    {
        Raffle::factory()->create(['status' => 'draft', 'title' => 'Lejana', 'draw_date' => now()->addMonths(3)]);
        $next = Raffle::factory()->create(['status' => 'draft', 'title' => 'Moto NS200', 'draw_date' => now()->addMonths(2)]);

        $this->assertStringContainsString('Moto NS200', $this->reply($this->text('5')));
        $this->assertStringContainsString('nombre y apellido', $this->reply($this->tap('raffle_interest')));
        $this->assertStringContainsString('Quedaste en la lista para Moto NS200', $this->reply($this->text('Ana Pérez')));
        $this->tap('raffle_interest');

        $interest = RaffleInterest::query()->sole();
        $this->assertSame([$next->id, 'Ana Pérez', '+573001112233', 20], [$interest->raffle_id, $interest->name, $interest->phone, $interest->discount_percent]);
        $this->assertSame('main_menu', ConversationState::query()->sole()->status);

        Filament::setCurrentPanel('admin');
        $this->actingAs(User::factory()->admin()->create());
        Livewire::test(ListRaffleInterests::class)->assertCanSeeTableRecords([$interest])->callAction('download')->assertFileDownloaded();
    }

    public function test_abandoned_purchases_show_the_step_and_can_be_downloaded(): void
    {
        $this->text('comprar');
        $this->tap('qty_2');
        $quantityStep = PurchaseAttempt::query()->sole();
        $this->assertSame(0, PurchaseAttempt::query()->abandoned()->count());

        $this->travel(2)->hours();
        $this->assertSame('mode', PurchaseAttempt::query()->abandoned()->sole()->last_step);

        $this->reserve();
        $this->travel(1)->hours();
        app(ExpireReservationAction::class)->execute(Purchase::query()->sole()->reservation);
        $expired = PurchaseAttempt::query()->latest('id')->first();
        $this->assertSame(['payment', PurchaseAttempt::ABANDONED], [$expired->last_step, $expired->status]);

        Customer::query()->sole()->forceFill(['name' => '=1+1'])->save();
        Filament::setCurrentPanel('admin');
        $this->actingAs(User::factory()->admin()->create());
        $page = Livewire::test(ListPurchaseAttempts::class)
            ->assertCanSeeTableRecords([$quantityStep, $expired])
            ->filterTable('last_step', 'payment')
            ->assertCanNotSeeTableRecords([$quantityStep])
            ->callAction('download')
            ->assertFileDownloaded();
        $csv = base64_decode(data_get($page->effects, 'download.content'));
        $this->assertStringContainsString("'=1+1;573001112233;", str_replace('"', '', $csv));
        $this->assertStringContainsString('Enviar el pago', $csv);
        $this->assertStringNotContainsString('Elegir o aleatorio', $csv);
        $this->assertDatabaseHas('admin_audit_logs', ['event' => 'report.downloaded']);

        // Si vuelve y compra, la consulta lo indica.
        $this->reserve();
        $this->photo();
        $this->assertTrue((bool) PurchaseAttempt::query()->withBoughtLater()->findOrFail($expired->id)->bought_later);
        Livewire::test(ListPurchaseAttempts::class)->filterTable('bought_later', false)->assertCanNotSeeTableRecords([$expired]);
    }

    public function test_csv_cells_are_never_formulas(): void
    {
        $this->assertSame("'=HYPERLINK(1)", CsvDownload::cell('=HYPERLINK(1)'));
        $this->assertSame('Ana', CsvDownload::cell('Ana'));
    }

    protected function reserve(): void
    {
        $this->text('comprar');
        $this->tap('qty_1');
        $this->tap('mode_random');
        $this->assertSame('purchase_payment_instructions', ConversationState::query()->sole()->status);
    }

    protected function approve(): void
    {
        app(ApprovePaymentAction::class)->execute(Purchase::query()->latest('id')->first()->payments()->sole());
    }

    /**
     * @return list<string>
     */
    protected function buttons(TestResponse $response): array
    {
        return array_column($response->json('responses.0.reply_buttons'), 'title');
    }

    protected function reply(TestResponse $response): string
    {
        return (string) $response->json('responses.0.reply');
    }

    protected function text(string $body): TestResponse
    {
        return $this->send(['type' => 'text', 'text' => ['body' => $body]]);
    }

    protected function tap(string $id): TestResponse
    {
        return $this->send(['type' => 'interactive', 'interactive' => ['type' => 'button_reply', 'button_reply' => ['id' => $id, 'title' => 'x']]]);
    }

    protected function photo(): TestResponse
    {
        return $this->send(['type' => 'image', 'image' => ['id' => 'media-'.fake()->uuid(), 'mime_type' => 'image/jpeg']]);
    }

    /**
     * @param  array<string, mixed>  $message
     */
    protected function send(array $message): TestResponse
    {
        return $this->postSignedWhatsappWebhook(['entry' => [['changes' => [['value' => [
            'contacts' => [['wa_id' => '573001112233', 'profile' => ['name' => 'anita']]],
            'messages' => [$message + ['id' => 'wamid.'.fake()->uuid(), 'from' => '573001112233', 'timestamp' => (string) now()->timestamp]],
        ]]]]]])->assertOk()->assertJsonMissingPath('responses.0.failed');
    }
}
