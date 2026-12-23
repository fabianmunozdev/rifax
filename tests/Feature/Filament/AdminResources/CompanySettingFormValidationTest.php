<?php

namespace Tests\Feature\Filament\AdminResources;

use App\Filament\Resources\CompanySettings\Pages\CreateCompanySetting;
use App\Filament\Resources\CompanySettings\Pages\EditCompanySetting;
use App\Models\CompanySetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class CompanySettingFormValidationTest extends TestCase
{
    use RefreshDatabase;

    public function test_company_setting_requires_bot_phone_support_phone_help_message_and_a_valid_currency_code(): void
    {
        $this->actingAs(User::factory()->admin()->create());

        Livewire::test(CreateCompanySetting::class)
            ->set('data', [
                'trade_name' => 'Rifax',
                'legal_name' => 'Rifax SAS',
                'tax_id' => '900000000-1',
                'whatsapp_bot_phone' => null,
                'support_phone' => null,
                'support_email' => 'soporte@rifax.test',
                'website_url' => 'https://rifax.test',
                'logo_path' => null,
                'terms_url' => null,
                'privacy_policy_url' => null,
                'currency_code' => '1$2',
                'default_locale' => 'es',
                'timezone' => 'America/Bogota',
                'primary_color' => '#F59E0B',
                'secondary_color' => '#111827',
                'accent_color' => '#DC2626',
                'help_message' => null,
            ])
            ->call('create')
            ->assertHasErrors([
                'data.whatsapp_bot_phone',
                'data.support_phone',
                'data.currency_code',
                'data.help_message',
            ]);
    }

    public function test_the_payment_notification_phone_must_differ_from_the_bot(): void
    {
        $this->actingAs(User::factory()->admin()->create());

        $company = CompanySetting::query()->create([
            'trade_name' => 'Rifax', 'whatsapp_bot_phone' => '+573222258582', 'support_phone' => '+573222258582',
            'currency_code' => 'COP', 'default_locale' => 'es', 'timezone' => 'America/Bogota', 'help_message' => 'Ayuda',
        ]);
        $form = Livewire::test(EditCompanySetting::class, ['record' => $company->getKey()]);

        foreach ([null, '573222258582', '3115556677'] as $invalid) {
            $form->set('data.payment_notification_phone', $invalid)->call('save')->assertHasErrors(['data.payment_notification_phone']);
        }

        $form->set('data.payment_notification_phone', '+573115556677')->call('save')->assertHasNoErrors();
        $this->assertSame('+573115556677', $company->fresh()->paymentNotificationPhone());
    }
}
