<?php

namespace Tests\Feature\Admin;

use App\Filament\Resources\Conversations\ConversationResource;
use App\Filament\Resources\Payments\PaymentResource;
use App\Filament\Support\AdminNavigationGroup;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminNavigationTest extends TestCase
{
    use RefreshDatabase;

    public function test_daily_work_comes_first_in_the_sidebar(): void
    {
        $this->assertSame(AdminNavigationGroup::Attention, ConversationResource::getNavigationGroup());
        $this->assertSame(AdminNavigationGroup::Attention, PaymentResource::getNavigationGroup());
        $this->assertSame(AdminNavigationGroup::Attention, AdminNavigationGroup::cases()[0]);

        $this->actingAs(User::factory()->admin()->create())
            ->withSession(['admin_locale' => 'es'])
            ->get('/admin')
            ->assertOk()
            ->assertSeeInOrder(['Atención diaria', 'Conversaciones', 'Pagos', 'Rifas y ventas', 'WhatsApp', 'Configuración', 'Control de acceso']);
    }

    public function test_payments_waiting_for_review_show_a_badge(): void
    {
        $this->assertNull(PaymentResource::getNavigationBadge());

        Payment::factory()->count(2)->create(['status' => 'pending_review']);
        Payment::factory()->create(['status' => 'approved']);

        $this->assertSame('2', PaymentResource::getNavigationBadge());
    }
}
