<?php

namespace Tests\Feature\WhatsApp\Webhook;

use App\Models\Customer;
use App\Models\WhatsappMessage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Nombres de usuario de WhatsApp: Meta envía el BSUID y puede omitir el teléfono.
 */
class WhatsappUsernamesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.whatsapp.webhook_app_secret', 'rifax-test-app-secret');
    }

    public function test_a_user_with_username_and_no_phone_gets_a_reply(): void
    {
        $response = $this->postSignedWhatsappWebhook($this->payload(
            message: ['from_user_id' => 'CO.13491208655302741918', 'type' => 'text', 'text' => ['body' => 'hola']],
            contact: ['user_id' => 'CO.13491208655302741918', 'profile' => ['name' => 'Ana', 'username' => 'ana.rifas']],
        ));

        $response->assertOk()->assertJsonMissingPath('responses.0.skipped');
        $this->assertNotNull($response->json('responses.0.reply'));

        $customer = Customer::query()->sole();
        $this->assertSame('CO.13491208655302741918', $customer->wa_user_id);
        $this->assertSame('ana.rifas', $customer->wa_username);
        $this->assertNull($customer->phone);
        $this->assertNull($customer->wa_id, 'El BSUID nunca debe guardarse como teléfono.');
        $this->assertSame('CO.13491208655302741918', $customer->whatsappRecipient());
    }

    public function test_the_same_person_is_one_customer_whether_or_not_the_phone_comes(): void
    {
        $this->postSignedWhatsappWebhook($this->payload(
            message: ['from' => '573001112233', 'from_user_id' => 'CO.555', 'type' => 'text', 'text' => ['body' => 'hola']],
            contact: ['wa_id' => '573001112233', 'user_id' => 'CO.555', 'profile' => ['name' => 'Ana']],
        ))->assertOk();

        $this->postSignedWhatsappWebhook($this->payload(
            message: ['from_user_id' => 'CO.555', 'type' => 'text', 'text' => ['body' => 'menu']],
            contact: ['user_id' => 'CO.555', 'profile' => ['name' => 'Ana', 'username' => 'ana']],
        ))->assertOk();

        $customer = Customer::query()->sole();
        $this->assertSame('+573001112233', $customer->phone);
        $this->assertSame('CO.555', $customer->wa_user_id);
        $this->assertSame('573001112233', $customer->whatsappRecipient(), 'Con teléfono se sigue enviando al teléfono.');
    }

    public function test_an_existing_phone_customer_is_linked_to_its_bsuid(): void
    {
        $existing = Customer::factory()->create(['phone' => '+573001112233', 'wa_id' => '573001112233']);

        $this->postSignedWhatsappWebhook($this->payload(
            message: ['from' => '573001112233', 'from_user_id' => 'CO.777', 'type' => 'text', 'text' => ['body' => 'hola']],
            contact: ['wa_id' => '573001112233', 'user_id' => 'CO.777'],
        ))->assertOk();

        $this->assertSame(1, Customer::query()->count());
        $this->assertSame('CO.777', $existing->fresh()->wa_user_id);
    }

    public function test_phone_number_change_moves_the_existing_customer(): void
    {
        $customer = Customer::factory()->create(['phone' => '+573001112233', 'wa_id' => '573001112233', 'wa_user_id' => 'CO.OLD1']);

        $this->postSignedWhatsappWebhook($this->payload(
            message: [
                'from' => '573001112233',
                'type' => 'system',
                'system' => [
                    'type' => 'user_changed_number',
                    'body' => 'User A changed from 573001112233 to 573009998877',
                    'wa_id' => '573009998877',
                    'user_id' => 'CO.NEW1',
                    'previous_user_id' => 'CO.OLD1',
                ],
            ],
            contact: null,
        ))->assertOk()->assertJsonPath('responses.0.identity_updated', true);

        $customer->refresh();
        $this->assertSame('+573009998877', $customer->phone);
        $this->assertSame('CO.NEW1', $customer->wa_user_id);
        $this->assertSame(1, Customer::query()->count());
    }

    public function test_unknown_and_media_message_types_are_stored_not_lost(): void
    {
        foreach (['audio', 'sticker', 'location', 'brand_new_type'] as $type) {
            $this->postSignedWhatsappWebhook($this->payload(
                message: ['from' => '573001112233', 'type' => $type, $type => []],
                contact: ['wa_id' => '573001112233'],
            ))->assertOk();
        }

        $this->assertSame(
            ['audio', 'sticker', 'location', 'other'],
            WhatsappMessage::query()->where('direction', 'inbound')->orderBy('id')->pluck('message_type')->all(),
        );
    }

    public function test_reactions_are_stored_without_a_bot_reply(): void
    {
        $this->postSignedWhatsappWebhook($this->payload(
            message: ['from' => '573001112233', 'type' => 'reaction', 'reaction' => ['message_id' => 'wamid.x', 'emoji' => '👍']],
            contact: ['wa_id' => '573001112233'],
        ))->assertOk()->assertJsonPath('responses.0.reply', null);

        $this->assertSame(0, WhatsappMessage::query()->where('direction', 'outbound')->count());
        $this->assertSame(1, WhatsappMessage::query()->where('message_type', 'reaction')->count());
    }

    public function test_meta_sends_to_the_bsuid_with_the_recipient_field(): void
    {
        config()->set('services.whatsapp.send_enabled', true);
        config()->set('services.whatsapp.provider', 'meta');
        config()->set('services.whatsapp.phone_number_id', '123');
        config()->set('services.whatsapp.access_token', 'test-token');
        $this->app->forgetInstance(\App\Services\WhatsApp\WhatsappProvider::class);
        Http::fake(['*' => Http::response(['messages' => [['id' => 'wamid.out']]])]);

        $this->postSignedWhatsappWebhook($this->payload(
            message: ['from_user_id' => 'CO.999', 'type' => 'text', 'text' => ['body' => 'hola']],
            contact: ['user_id' => 'CO.999'],
        ))->assertOk()->assertJsonPath('responses.0.delivery_status', 'sent');

        Http::assertSent(fn ($request) => $request['recipient'] === 'CO.999' && ! isset($request['to']));
    }

    public function test_one_bad_message_does_not_drop_the_rest_of_the_batch(): void
    {
        $payload = $this->payload(
            message: ['type' => 'text', 'text' => ['body' => 'sin remitente']],
            contact: null,
        );
        $payload['entry'][0]['changes'][0]['value']['messages'][] = [
            'id' => 'wamid.ok', 'from' => '573001112233', 'type' => 'text', 'text' => ['body' => 'hola'],
        ];
        $payload['entry'][0]['changes'][0]['value']['contacts'] = [['wa_id' => '573001112233'], ['wa_id' => '573004445566']];

        $this->postSignedWhatsappWebhook($payload)
            ->assertOk()
            ->assertJsonPath('responses.0.skipped', true);

        $this->assertDatabaseHas('whatsapp_messages', ['provider_message_id' => 'wamid.ok']);
    }

    /**
     * @param  array<string, mixed>  $message
     * @param  array<string, mixed>|null  $contact
     * @return array<string, mixed>
     */
    protected function payload(array $message, ?array $contact): array
    {
        return [
            'entry' => [[
                'changes' => [[
                    'value' => array_filter([
                        'contacts' => $contact !== null ? [$contact] : null,
                        'messages' => [['id' => 'wamid.'.fake()->uuid(), 'timestamp' => (string) now()->timestamp] + $message],
                    ]),
                ]],
            ]],
        ];
    }
}
