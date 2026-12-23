<?php

namespace Tests\Feature\WhatsApp;

use App\Actions\WhatsApp\Bot\BotMessages;
use App\Livewire\ConversationChat;
use App\Models\ConversationState;
use App\Models\Customer;
use App\Models\PrivacyConsent;
use App\Models\Purchase;
use App\Models\Raffle;
use App\Models\User;
use App\Models\WhatsappMessage;
use App\Services\WhatsApp\WhatsappProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use LogicException;
use Tests\TestCase;

class ConsentAndMediaTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.whatsapp.webhook_app_secret', 'rifax-test-app-secret');
        config()->set('services.whatsapp.provider', 'meta');
        config()->set('services.whatsapp.access_token', 'test-token');
        config()->set('services.whatsapp.api_base_url', 'https://graph.facebook.com');
        config()->set('services.whatsapp.graph_version', 'v23.0');
        $this->app->forgetInstance(WhatsappProvider::class);
    }

    /**
     * Cliente nuevo con su comprobante ya enviado: el bot le acaba de pedir el nombre.
     */
    protected function sendProofAsNewCustomer(): void
    {
        Storage::fake('local');
        Http::fake();
        $this->postSignedWhatsappWebhook($this->payload(['type' => 'text', 'text' => ['body' => 'hola']]))->assertOk();
        $customer = Customer::query()->sole();
        $purchase = Purchase::factory()->for($customer)->for(Raffle::factory()->published()->create())
            ->create(['status' => 'reserved', 'reserved_until' => now()->addMinutes(15)]);
        ConversationState::query()->update(['status' => 'purchase_payment_instructions', 'purchase_id' => $purchase->id]);
        $customer->whatsappMessages()->create([
            'direction' => 'outbound', 'message_type' => 'text', 'status' => 'sent',
            'body_text' => app(BotMessages::class)->renderReservationConfirmation($purchase)->body,
        ]);

        $this->postSignedWhatsappWebhook($this->payload(['type' => 'image', 'image' => ['id' => 'PROOF', 'mime_type' => 'image/jpeg']]))
            ->assertJsonPath('responses.0.conversation_status', 'onboarding_collect_name');
    }

    public function test_sending_the_name_stores_full_evidence_of_the_consent(): void
    {
        $this->sendProofAsNewCustomer();

        $this->postSignedWhatsappWebhook($this->payload(
            ['id' => 'wamid.CONSENT1', 'timestamp' => '1797400000', 'type' => 'text', 'text' => ['body' => 'Ana Pérez']],
        ))->assertOk();

        $consent = PrivacyConsent::query()->sole();
        $customer = Customer::query()->sole();

        $this->assertSame(PrivacyConsent::DECISION_ACCEPTED, $consent->decision);
        $this->assertSame('whatsapp', $consent->channel);
        $this->assertSame('wamid.CONSENT1', $consent->provider_message_id);
        $this->assertSame('Ana Pérez', $consent->response_text);
        $this->assertSame('CO.555', $consent->wa_user_id);
        $this->assertSame('+573001112233', $consent->wa_phone);
        $this->assertSame(1797400000, $consent->provider_timestamp->timestamp);
        $this->assertTrue($consent->signature_verified);
        $this->assertStringContainsString('Al pagar aceptas los términos y el tratamiento de tus datos', (string) $consent->prompt_text);
        // El enlace va en el menú, no aquí; pero se indica dónde consultar la política.
        $this->assertStringNotContainsString('http', (string) $consent->prompt_text);
        $this->assertStringContainsString('en el menú, opción 6', (string) $consent->prompt_text);
        $this->assertStringEndsWith('/politica-de-privacidad', (string) $consent->policy_url);
        $this->assertNotNull($customer->accepted_privacy_at);
    }

    public function test_rejecting_privacy_is_also_recorded_and_evidence_is_immutable(): void
    {
        $this->sendProofAsNewCustomer();
        $this->postSignedWhatsappWebhook($this->payload(['type' => 'text', 'text' => ['body' => 'no acepto']]));

        $consent = PrivacyConsent::query()->sole();
        $this->assertSame(PrivacyConsent::DECISION_REJECTED, $consent->decision);
        $this->assertNull(Customer::query()->sole()->accepted_privacy_at);

        $this->expectException(LogicException::class);
        $consent->update(['decision' => PrivacyConsent::DECISION_ACCEPTED]);
    }

    public function test_inbound_image_and_voice_note_are_downloaded_and_shown_in_chat(): void
    {
        Storage::fake('local');
        Http::fake([
            'graph.facebook.com/v23.0/IMG1' => Http::response(['url' => 'https://lookaside.fbsbx.com/img1', 'mime_type' => 'image/jpeg', 'file_size' => 4]),
            'graph.facebook.com/v23.0/AUD1' => Http::response(['url' => 'https://lookaside.fbsbx.com/aud1', 'mime_type' => 'audio/ogg; codecs=opus', 'file_size' => 4]),
            'lookaside.fbsbx.com/img1' => Http::response('JPEG'),
            'lookaside.fbsbx.com/aud1' => Http::response('OGGS'),
        ]);

        $this->postSignedWhatsappWebhook($this->payload(['type' => 'image', 'image' => ['id' => 'IMG1', 'mime_type' => 'image/jpeg', 'caption' => 'mi foto']]))->assertOk();
        $this->postSignedWhatsappWebhook($this->payload(['type' => 'audio', 'audio' => ['id' => 'AUD1', 'mime_type' => 'audio/ogg; codecs=opus', 'voice' => true]]))->assertOk();

        $image = WhatsappMessage::query()->where('message_type', 'image')->sole();
        $audio = WhatsappMessage::query()->where('message_type', 'audio')->sole();
        Storage::disk('local')->assertExists($image->payload_json['media']['path']);
        Storage::disk('local')->assertExists($audio->payload_json['media']['path']);
        $this->assertSame('image/jpeg', $image->payload_json['media']['mime_type']);

        $agent = User::factory()->operator()->create();
        $this->actingAs($agent);

        $this->get(route('admin.whatsapp-media.show', $audio))
            ->assertOk()
            ->assertHeader('Content-Type', 'audio/ogg; codecs=opus');

        $state = ConversationState::query()->sole();
        Livewire::test(ConversationChat::class, ['record' => $state])
            ->assertSeeHtml('src="'.route('admin.whatsapp-media.show', $image).'"')
            ->assertSeeHtml('<audio src="'.route('admin.whatsapp-media.show', $audio).'"')
            ->assertSee('mi foto');
    }

    public function test_media_download_failure_does_not_break_the_bot(): void
    {
        Storage::fake('local');
        Http::fake(['*' => Http::response(['error' => 'boom'], 500)]);

        $this->postSignedWhatsappWebhook($this->payload(['type' => 'audio', 'audio' => ['id' => 'AUD2']]))
            ->assertOk()
            ->assertJsonMissingPath('responses.0.failed');

        $audio = WhatsappMessage::query()->where('message_type', 'audio')->sole();
        $this->assertNotEmpty($audio->payload_json['media']['error']);
    }

    public function test_media_is_private(): void
    {
        $message = WhatsappMessage::factory()->for(Customer::factory())->create([
            'direction' => 'inbound',
            'message_type' => 'image',
            'payload_json' => ['media' => ['disk' => 'local', 'path' => 'whatsapp-media/x.jpg']],
        ]);

        $this->get(route('admin.whatsapp-media.show', $message))->assertRedirect();

        $this->actingAs(User::factory()->create());
        $this->get(route('admin.whatsapp-media.show', $message))->assertForbidden();
    }

    /**
     * @param  array<string, mixed>  $message
     * @return array<string, mixed>
     */
    protected function payload(array $message): array
    {
        return [
            'entry' => [[
                'changes' => [[
                    'value' => [
                        'contacts' => [['wa_id' => '573001112233', 'user_id' => 'CO.555', 'profile' => ['name' => 'Ana']]],
                        'messages' => [$message + ['id' => 'wamid.'.fake()->uuid(), 'from' => '573001112233', 'from_user_id' => 'CO.555', 'timestamp' => (string) now()->timestamp]],
                    ],
                ]],
            ]],
        ];
    }
}
