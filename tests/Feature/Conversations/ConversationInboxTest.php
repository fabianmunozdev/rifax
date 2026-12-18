<?php

namespace Tests\Feature\Conversations;

use App\Filament\Resources\Conversations\ConversationResource;
use App\Livewire\ConversationInbox;
use App\Models\ConversationState;
use App\Models\Customer;
use App\Models\User;
use App\Models\WhatsappMessage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class ConversationInboxTest extends TestCase
{
    use RefreshDatabase;

    public function test_conversations_index_is_the_whatsapp_style_inbox(): void
    {
        $this->actingAs(User::factory()->operator()->create());
        $this->conversation('Ana Pérez', 'Hola, ¿cómo compro?');

        $this->get(ConversationResource::getUrl('index'))
            ->assertOk()
            ->assertSeeLivewire(ConversationInbox::class)
            ->assertSee('Ana Pérez')
            ->assertSee('Hola, ¿cómo compro?');

        // La tabla con filtros sigue disponible.
        $this->get(ConversationResource::getUrl('list'))->assertOk();
    }

    public function test_selecting_a_chat_shows_it_beside_the_list_and_can_be_taken(): void
    {
        $agent = User::factory()->operator()->create();
        $this->actingAs($agent);
        $state = $this->conversation('Camilo Muñoz', 'Quiero un asesor', ['handoff_status' => 'requested', 'handoff_requested_at' => now()]);
        $this->conversation('Laura Gómez', '¿A qué hora es el sorteo?');

        Livewire::test(ConversationInbox::class)
            ->assertSee('Espera asesor')
            ->call('select', $state->id)
            ->assertSet('selectedId', $state->id)
            ->assertSee('Tomar chat')
            ->call('take')
            ->assertSee('Devolver al bot');

        $this->assertSame($agent->id, $state->fresh()->assigned_user_id);
        $this->assertSame(ConversationState::HANDOFF_ACTIVE, $state->fresh()->handoff_status);
    }

    public function test_filters_and_search_narrow_the_list(): void
    {
        $this->actingAs(User::factory()->operator()->create());
        $this->conversation('Camilo Muñoz', 'Quiero un asesor', ['handoff_status' => 'requested', 'handoff_requested_at' => now()]);
        $this->conversation('Laura Gómez', '¿A qué hora es el sorteo?');

        Livewire::test(ConversationInbox::class)
            ->call('setFilter', 'waiting')
            ->assertSee('Camilo Muñoz')
            ->assertDontSee('Laura Gómez')
            ->call('setFilter', 'all')
            ->set('search', 'laura')
            ->assertSee('Laura Gómez')
            ->assertDontSee('Camilo Muñoz');
    }

    public function test_media_previews_are_readable(): void
    {
        $message = new WhatsappMessage(['message_type' => 'audio', 'body_text' => null]);
        $this->assertSame('🎤 Audio', ConversationInbox::previewText($message));

        $doc = new WhatsappMessage(['message_type' => 'document', 'body_text' => null, 'payload_json' => ['document' => ['filename' => 'pago.pdf']]]);
        $this->assertSame('📄 pago.pdf', ConversationInbox::previewText($doc));
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    protected function conversation(string $name, string $lastText, array $attributes = []): ConversationState
    {
        $customer = Customer::factory()->create(['name' => $name]);

        WhatsappMessage::query()->create([
            'customer_id' => $customer->id,
            'direction' => 'inbound',
            'message_type' => 'text',
            'body_text' => $lastText,
            'payload_json' => [],
            'provider_created_at' => now(),
        ]);

        return ConversationState::factory()->for($customer)->create(array_merge([
            'channel' => 'whatsapp',
            'status' => 'main_menu',
            'last_user_message_at' => now(),
        ], $attributes));
    }
}
