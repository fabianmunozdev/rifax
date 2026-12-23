<?php

namespace Tests\Feature\WhatsApp\Outbound;

use App\Actions\Payments\ApprovePaymentAction;
use App\Actions\Payments\SubmitPaymentProofAction;
use App\Actions\Purchases\ReserveNumbersAction;
use App\Jobs\DispatchWhatsappMessageJob;
use App\Models\Customer;
use App\Models\PaymentMethod;
use App\Models\Raffle;
use App\Models\RaffleNumber;
use App\Models\User;
use App\Models\WhatsappMessage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class QueueTicketDocumentTest extends TestCase
{
    use RefreshDatabase;

    public function test_approving_a_payment_sends_the_ticket_link_and_not_the_image(): void
    {
        Queue::fake([
            DispatchWhatsappMessageJob::class,
        ]);
        Storage::fake('public');

        config()->set('services.whatsapp.send_enabled', true);
        config()->set('app.url', 'http://localhost');

        $customer = Customer::factory()->create();
        $reviewer = User::factory()->create();
        $raffle = Raffle::factory()->published()->create([
            'title' => 'Rifa Documento',
        ]);

        PaymentMethod::query()->create([
            'name' => 'Transferencia',
            'slug' => 'transferencia',
            'status' => 'active',
            'instructions' => 'Transfiere y envia el comprobante.',
            'account_holder' => 'Rifax SAS',
            'account_reference' => '123456789',
            'details_json' => ['bank' => 'Demo'],
            'sort_order' => 10,
            'is_visible' => true,
        ]);

        RaffleNumber::factory()->for($raffle)->create(['number' => '0001']);
        RaffleNumber::factory()->for($raffle)->create(['number' => '0002']);

        $purchase = app(ReserveNumbersAction::class)->execute($customer, $raffle, ['0001', '0002']);

        $whatsappMessage = WhatsappMessage::factory()
            ->for($customer)
            ->inboundImage()
            ->create();

        $payment = app(SubmitPaymentProofAction::class)->execute(
            purchase: $purchase,
            whatsappMessage: $whatsappMessage,
            storagePath: 'payment-proofs/test-proof.png',
        );

        app(ApprovePaymentAction::class)->execute($payment, $reviewer);

        // El aviso con "Ver boleto" y, después, los otros botones; la imagen se genera pero no se envía.
        [$notice, $more] = WhatsappMessage::query()->where('customer_id', $customer->id)->where('direction', 'outbound')->oldest('id')->get()->all();
        $ticket = $purchase->fresh('ticket')->ticket;

        $this->assertSame(['interactive', 'interactive'], [$notice->message_type, $more->message_type]);
        $this->assertSame($ticket->public_url, data_get($notice->payload_json, 'interactive.action.parameters.url'));
        $this->assertSame('queued', $notice->status);
        $this->assertSame($ticket->id, data_get($notice->payload_json, 'ticket_id'));
        $this->assertTrue(Storage::disk('public')->exists($ticket->image_path));

        Queue::assertPushed(DispatchWhatsappMessageJob::class, 2);
    }
}
