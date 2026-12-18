<?php

namespace Tests\Feature\WhatsApp;

use App\Actions\WhatsApp\Bot\BotMessages;
use App\Models\ConversationState;
use App\Models\Customer;
use App\Models\LegalPage;
use App\Models\Purchase;
use App\Models\Raffle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Reproduce la conversación real de producción del 2026-12-16 en la que el bot
 * respondió de forma incoherente (menú de ayuda, audios, PDF, nombre del cliente).
 */
class BotCoherenceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.whatsapp.webhook_app_secret', 'rifax-test-app-secret');
        config()->set('services.whatsapp.send_enabled', false);
    }

    public function test_help_menu_options_answer_what_they_promise(): void
    {
        $state = $this->stateFor($this->customer());

        $help = $this->send(['type' => 'text', 'text' => ['body' => '7']]);
        $this->assertStringContainsString('4. Hablar con un asesor', $help->json('responses.0.reply'));
        $this->assertSame('info_help', $state->fresh()->status);

        // "2" en la ayuda son los métodos de pago, no "Números disponibles".
        $payments = $this->send(['type' => 'text', 'text' => ['body' => '2']]);
        $this->assertStringNotContainsString('número(s) disponibles', $payments->json('responses.0.reply'));
        $this->assertSame('main_menu', $state->fresh()->status);

        $this->send(['type' => 'text', 'text' => ['body' => '7']]);
        $agent = $this->send(['type' => 'text', 'text' => ['body' => '4']]);
        $this->assertStringContainsString('asesor', $agent->json('responses.0.reply'));
        $this->assertSame(ConversationState::HANDOFF_REQUESTED, $state->fresh()->handoff_status);
    }

    public function test_help_buttons_map_to_help_options(): void
    {
        $state = $this->stateFor($this->customer(), ['status' => 'info_help']);

        $this->send(['type' => 'interactive', 'interactive' => ['type' => 'button_reply', 'button_reply' => ['id' => 'help_3', 'title' => 'Mis compras']]])
            ->assertJsonPath('responses.0.conversation_status', 'main_menu');

        $this->assertNull($state->fresh()->handoff_status);
    }

    public function test_whatsapp_profile_name_never_overwrites_the_name_given_by_the_customer(): void
    {
        $customer = $this->customer(['name' => 'Fabian Muñoz', 'document_number' => '1110470213']);
        $this->stateFor($customer);

        $this->send(['type' => 'text', 'text' => ['body' => 'hola']], profileName: 'FabianM');

        $customer->refresh();
        $this->assertSame('Fabian Muñoz', $customer->name);
        $this->assertSame('FabianM', $customer->wa_profile_name);
    }

    public function test_a_name_only_from_the_profile_is_asked_again_before_buying(): void
    {
        $customer = Customer::factory()->create([
            'phone' => '+573001112233',
            'wa_id' => '573001112233',
            'name' => 'FabianM',
            'wa_profile_name' => 'FabianM',
            'name_confirmed_at' => null,
            'document_number' => null,
            'accepted_privacy_at' => now(),
        ]);
        Raffle::factory()->published()->create();
        $this->stateFor($customer);

        $this->send(['type' => 'text', 'text' => ['body' => '1']], profileName: 'FabianM')
            ->assertJsonPath('responses.0.conversation_status', 'onboarding_collect_name');
    }

    public function test_voice_note_gets_a_clear_reply_and_keeps_the_conversation_step(): void
    {
        $state = $this->stateFor($this->customer(), ['status' => 'purchase_paid']);

        $response = $this->send(['type' => 'audio', 'audio' => ['id' => 'media-1', 'mime_type' => 'audio/ogg', 'voice' => true]]);

        $this->assertStringContainsString('audio', $response->json('responses.0.reply'));
        $this->assertStringNotContainsString('compra anterior', $response->json('responses.0.reply'));
        $this->assertSame('purchase_paid', $state->fresh()->status);
    }

    public function test_document_outside_a_payment_step_is_acknowledged(): void
    {
        $this->stateFor($this->customer());

        $response = $this->send(['type' => 'document', 'document' => ['id' => 'media-2', 'mime_type' => 'application/pdf', 'filename' => 'x.pdf']]);

        $this->assertStringContainsString('Recibimos tu archivo', $response->json('responses.0.reply'));
    }

    public function test_pdf_is_accepted_as_payment_proof(): void
    {
        $customer = $this->customer(['document_number' => '123', 'accepted_privacy_at' => now()]);
        $raffle = Raffle::factory()->published()->create();
        $purchase = Purchase::factory()->for($customer)->for($raffle)->create(['status' => 'reserved', 'reserved_until' => now()->addMinutes(15)]);
        $this->stateFor($customer, ['status' => 'purchase_payment_instructions', 'purchase_id' => $purchase->id, 'current_raffle_id' => $raffle->id]);

        $response = $this->send(['type' => 'document', 'document' => ['id' => 'media-3', 'mime_type' => 'application/pdf', 'filename' => 'comprobante.pdf']]);

        $this->assertStringContainsString('recibido tu comprobante', $response->json('responses.0.reply'));
        $this->assertSame('payment_submitted', $purchase->fresh()->status);
        $this->assertSame('application/pdf', $purchase->payments()->latest('id')->first()->proofs()->first()->mime_type);
    }

    public function test_greeting_only_opens_a_new_conversation(): void
    {
        $state = $this->stateFor($this->customer());

        $first = $this->send(['type' => 'text', 'text' => ['body' => 'hola']]);
        $this->assertStringContainsString('Hola, soy el asistente', $first->json('responses.0.reply'));

        $second = $this->send(['type' => 'text', 'text' => ['body' => 'MENU']]);
        $this->assertStringNotContainsString('Hola, soy el asistente', $second->json('responses.0.reply'));
        $this->assertStringContainsString('1. Comprar', $second->json('responses.0.reply'));

        $state->fresh()->forceFill(['last_user_message_at' => now()->subHours(8)])->save();
        $later = $this->send(['type' => 'text', 'text' => ['body' => 'hola']]);
        $this->assertStringContainsString('Hola, soy el asistente', $later->json('responses.0.reply'));
    }

    public function test_my_numbers_are_shown_in_spanish_with_the_raffle_name(): void
    {
        $customer = $this->customer();
        $raffle = Raffle::factory()->published()->create(['title' => 'Casco KYT']);
        Purchase::factory()->for($customer)->for($raffle)->create(['status' => 'paid', 'raffle_title_snapshot' => 'Casco KYT']);
        $this->stateFor($customer);

        $reply = $this->send(['type' => 'text', 'text' => ['body' => '3']])->json('responses.0.reply');

        $this->assertStringContainsString('Casco KYT', $reply);
        $this->assertStringContainsString('pago aprobado', $reply);
        $this->assertStringNotContainsString('paid', $reply);
    }

    public function test_lottery_name_is_not_repeated(): void
    {
        $raffle = Raffle::factory()->make([
            'lottery_text' => 'Lotería de Medellín',
            'lottery_name' => 'Lotería de Medellín',
            'lottery_draw_number' => '2123',
        ]);

        $this->assertSame('Lotería de Medellín sorteo #2123', app(BotMessages::class)->formatLotteryReference($raffle));
    }

    public function test_comprar_starts_a_purchase_from_the_menu(): void
    {
        $customer = $this->customer(['document_number' => '123', 'accepted_privacy_at' => now()]);
        Raffle::factory()->published()->create();
        $this->stateFor($customer);

        $this->send(['type' => 'text', 'text' => ['body' => 'comprar']])
            ->assertJsonPath('responses.0.conversation_status', 'purchase_select_raffle');
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    protected function customer(array $attributes = []): Customer
    {
        return Customer::factory()->create(array_merge([
            'phone' => '+573001112233',
            'wa_id' => '573001112233',
            'name' => 'Ana',
        ], $attributes));
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    protected function stateFor(Customer $customer, array $attributes = []): ConversationState
    {
        return ConversationState::factory()->for($customer)->create(array_merge([
            'channel' => 'whatsapp',
            'status' => 'main_menu',
            'last_user_message_at' => null,
        ], $attributes));
    }

    /**
     * @param  array<string, mixed>  $message
     */
    protected function send(array $message, string $profileName = 'Ana'): TestResponse
    {
        return $this->postSignedWhatsappWebhook([
            'entry' => [[
                'changes' => [[
                    'value' => [
                        'contacts' => [['wa_id' => '573001112233', 'profile' => ['name' => $profileName]]],
                        'messages' => [$message + ['id' => 'wamid.'.fake()->uuid(), 'from' => '573001112233', 'timestamp' => (string) now()->timestamp]],
                    ],
                ]],
            ]],
        ])->assertOk();
    }

    public function test_typed_name_equal_to_the_profile_name_moves_on_to_the_document(): void
    {
        $customer = Customer::factory()->create([
            'phone' => '+573001112233',
            'wa_id' => '573001112233',
            'name' => 'Camilo Muñoz',
            'wa_profile_name' => 'Camilo Muñoz',
            'name_confirmed_at' => null,
            'document_number' => null,
            'accepted_privacy_at' => now(),
        ]);
        $this->stateFor($customer, ['status' => 'onboarding_collect_name']);

        $this->send(['type' => 'text', 'text' => ['body' => 'Camilo Muñoz']], profileName: 'Camilo Muñoz')
            ->assertJsonPath('responses.0.conversation_status', 'onboarding_collect_document');

        $this->assertNotNull($customer->fresh()->name_confirmed_at);
    }

    public function test_menu_option_six_shows_the_policy_links(): void
    {
        $this->publishLegalPages();
        $this->stateFor($this->customer());

        $menu = $this->send(['type' => 'text', 'text' => ['body' => 'menu']])->json('responses.0.reply');
        $this->assertStringContainsString('6. Condiciones y privacidad', $menu);

        $reply = $this->send(['type' => 'text', 'text' => ['body' => '6']])->json('responses.0.reply');
        $this->assertStringContainsString('/politica-de-privacidad', $reply);
        $this->assertStringContainsString('/terminos-y-condiciones', $reply);
    }

    public function test_asking_for_the_policy_during_consent_keeps_the_customer_in_the_purchase(): void
    {
        $this->publishLegalPages();
        $customer = $this->customer(['accepted_privacy_at' => null]);
        $state = $this->stateFor($customer, ['status' => 'onboarding_privacy_consent']);

        $reply = $this->send(['type' => 'text', 'text' => ['body' => 'política']])->json('responses.0.reply');

        $this->assertStringContainsString('/politica-de-privacidad', $reply);
        $this->assertStringContainsString('Responde ACEPTO o NO ACEPTO', $reply);
        $this->assertSame('onboarding_privacy_consent', $state->fresh()->status);

        $this->send(['type' => 'text', 'text' => ['body' => 'ACEPTO']])->assertOk();
        $this->assertNotNull($customer->fresh()->accepted_privacy_at);
    }

    protected function publishLegalPages(): void
    {
        foreach ([LegalPage::TERMS, LegalPage::PRIVACY] as $slug) {
            LegalPage::query()->updateOrCreate(['slug' => $slug], ['title' => $slug, 'body' => '<p>Texto</p>', 'is_published' => true, 'published_at' => now()]);
        }
    }
}
