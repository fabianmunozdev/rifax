<?php

namespace Tests\Feature\WhatsApp;

use App\Actions\Payments\RejectPaymentAction;
use App\Actions\Payments\SubmitPaymentProofAction;
use App\Actions\Purchases\ExpireReservationAction;
use App\Actions\Purchases\ReserveNumbersAction;
use App\Actions\WhatsApp\QueueOperationalCampaignWhatsappAction;
use App\Models\CompanySetting;
use App\Models\ConversationState;
use App\Models\Customer;
use App\Models\Payment;
use App\Models\PaymentProof;
use App\Models\Purchase;
use App\Models\Raffle;
use App\Models\RaffleNumber;
use App\Models\Ticket;
use App\Models\WhatsappMessage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use InvalidArgumentException;
use RuntimeException;
use Tests\TestCase;

class PaymentConversationTest extends TestCase
{
    use RefreshDatabase;

    protected Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.whatsapp.webhook_app_secret', 'rifax-test-app-secret');
        config()->set('services.whatsapp.send_enabled', false);

        $this->customer = Customer::factory()->create(['phone' => '+573001112233', 'wa_id' => '573001112233', 'name' => 'Ana']);
    }

    public function test_the_customer_is_told_why_the_payment_was_rejected(): void
    {
        $payment = $this->submittedPayment();
        $this->state(['status' => 'purchase_under_review', 'purchase_id' => $payment->purchase_id]);

        app(RejectPaymentAction::class)->execute($payment, "La imagen\nestá borrosa.");

        $notice = $this->outbound()->sole();
        $this->assertSame('text', $notice->message_type);
        $this->assertStringContainsString('Motivo: La imagen está borrosa.', $notice->body_text);
        $this->assertStringContainsString('nuevo comprobante', $notice->body_text);
        $this->assertStringNotContainsString('{', $notice->body_text);
    }

    public function test_outside_the_24h_window_the_notice_uses_the_meta_template(): void
    {
        $payment = $this->submittedPayment();
        $this->state(['status' => 'purchase_under_review', 'purchase_id' => $payment->purchase_id, 'last_user_message_at' => now()->subDays(2)]);

        app(RejectPaymentAction::class)->execute($payment, "Valor\nincompleto");

        $notice = $this->outbound()->sole();
        $this->assertSame('template', $notice->message_type);
        $this->assertSame('payment_rejected', data_get($notice->payload_json, 'template.name'));
        $this->assertSame('Valor incompleto', data_get($notice->payload_json, 'template.components.0.parameters.2.text'));
    }

    public function test_after_the_draw_no_new_proof_is_requested(): void
    {
        $payment = $this->submittedPayment(['draw_date' => now()->subDay()->toDateString()]);
        $this->state(['status' => 'purchase_under_review', 'purchase_id' => $payment->purchase_id]);

        app(RejectPaymentAction::class)->execute($payment, 'No llegó el dinero.');

        $this->assertStringContainsString('El sorteo ya comenzó', $this->outbound()->sole()->body_text);
    }

    public function test_a_failed_notice_does_not_undo_the_rejection(): void
    {
        $payment = $this->submittedPayment();
        $this->mock(QueueOperationalCampaignWhatsappAction::class)->shouldReceive('execute')->once()->andThrow(new RuntimeException('caído'));

        app(RejectPaymentAction::class)->execute($payment, 'Motivo');

        $this->assertSame('rejected', $payment->fresh()->status);
    }

    public function test_a_new_proof_is_accepted_even_if_the_customer_went_back_to_the_menu(): void
    {
        $payment = $this->submittedPayment();
        $state = $this->state(['status' => 'purchase_under_review', 'purchase_id' => $payment->purchase_id]);

        $this->text('MENU');
        $this->assertNull($state->fresh()->purchase_id);
        app(RejectPaymentAction::class)->execute($payment, 'Borroso');

        $reply = $this->send(['type' => 'image', 'image' => ['id' => 'media-9', 'mime_type' => 'image/jpeg']]);

        $this->assertStringContainsString('recibido tu comprobante', $reply->json('responses.0.reply'));
        $this->assertSame('payment_submitted', $payment->purchase->fresh()->status);
        $this->assertSame('purchase_under_review', $state->fresh()->status);
    }

    public function test_the_proof_can_be_replaced_while_under_review_even_from_the_menu(): void
    {
        $payment = $this->submittedPayment();
        $old = PaymentProof::query()->create(['payment_id' => $payment->id, 'storage_disk' => 'local', 'storage_path' => 'viejo.jpg', 'uploaded_at' => now()]);
        $this->state();

        $this->assertStringContainsString('Envía la nueva foto', $this->text('REEMPLAZAR')->json('responses.0.reply'));
        $this->assertStringContainsString('Hemos reemplazado', $this->sendProof());

        $proofs = $payment->fresh()->proofs;
        $this->assertSame(1, Payment::query()->count());
        $this->assertCount(2, $proofs);
        $this->assertNotSame($old->id, $proofs->first()->id);
        $this->assertSame('pending_review', $payment->fresh()->status);
    }

    public function test_a_reviewed_payment_cannot_have_its_proof_replaced(): void
    {
        $payment = $this->submittedPayment();
        $message = WhatsappMessage::factory()->for($this->customer)->inboundImage()->create();
        Payment::query()->update(['status' => 'approved']);

        $this->expectException(InvalidArgumentException::class);
        app(SubmitPaymentProofAction::class)->execute($payment->purchase, $message, 'x.jpg', replacing: $payment);
    }

    public function test_the_team_is_told_about_the_replaced_proof(): void
    {
        CompanySetting::query()->create(['trade_name' => 'Mega Elite', 'support_phone' => '+573009998877']);
        $purchase = $this->submittedPayment()->purchase;
        Payment::query()->delete();
        $purchase->forceFill(['status' => 'reserved'])->save();
        $this->state(['status' => 'purchase_payment_instructions', 'purchase_id' => $purchase->id]);

        $this->sendProof();
        $this->sendProof();

        $this->assertSame(2, WhatsappMessage::query()->whereRaw("payload_json->>'intent' = 'admin_payment_proof_submitted'")->count());
    }

    public function test_the_proof_of_a_reservation_is_accepted_after_going_back_to_the_menu(): void
    {
        foreach (['main_menu', 'purchase_select_raffle'] as $status) {
            $payment = $this->submittedPayment();
            $purchase = $payment->purchase;
            $payment->delete();
            $purchase->forceFill(['status' => 'reserved'])->save();
            ConversationState::query()->delete();
            $this->state(['status' => $status]);

            $this->assertStringContainsString('recibido tu comprobante', $this->sendProof());
            $this->assertSame('payment_submitted', $purchase->fresh()->status);
        }
    }

    public function test_a_loose_photo_never_replaces_a_proof_under_review(): void
    {
        $this->submittedPayment();
        $this->state();

        $this->assertStringContainsString('no estamos esperando un comprobante', $this->sendProof());
        $this->assertSame(0, PaymentProof::query()->count());
    }

    public function test_the_expiry_notice_is_sent_once_with_buttons(): void
    {
        $raffle = Raffle::factory()->published()->create();
        RaffleNumber::factory()->for($raffle)->create(['number' => '0001']);
        $this->state();
        $reservation = app(ReserveNumbersAction::class)->execute($this->customer, $raffle, ['0001'])->reservation;
        $reservation->forceFill(['expires_at' => now()->subMinute()])->save();

        app(ExpireReservationAction::class)->execute($reservation);

        $notice = $this->outbound()->sole();
        $this->assertSame('interactive', $notice->message_type);
        $this->assertSame('expired_new_purchase', data_get($notice->payload_json, 'interactive_buttons.0.id'));
        $this->assertSame('purchase_expired', data_get($notice->payload_json, 'intent'));
    }

    public function test_the_ticket_button_delivers_the_ticket(): void
    {
        $ticket = $this->ticketFor($this->customer);
        $this->ticketFor($this->customer);
        $this->state(['status' => 'purchase_paid']);

        $response = $this->button('view_ticket:'.$ticket->id);

        $this->assertStringContainsString('Este es tu boleto', $response->json('responses.0.reply'));
        $this->assertSame($ticket->public_url, $response->json('responses.0.reply_link.url'));
        $this->assertSame($ticket->id, data_get($this->outbound()->where('message_type', 'document')->sole()->payload_json, 'ticket_id'));
    }

    public function test_old_buttons_and_typed_text_list_the_tickets(): void
    {
        $first = $this->ticketFor($this->customer);
        $second = $this->ticketFor($this->customer);
        $this->state(['status' => 'purchase_paid']);

        foreach ([$this->button('view_ticket:paid'), $this->text('ver mi boleto')] as $response) {
            $this->assertSame(
                ['view_ticket:'.$second->id, 'view_ticket:'.$first->id],
                array_column($response->json('responses.0.reply_buttons'), 'id'),
            );
        }
    }

    public function test_a_ticket_of_another_customer_is_never_shown(): void
    {
        $foreign = $this->ticketFor(Customer::factory()->create());
        $this->state();

        $reply = $this->text('VER BOLETO '.$foreign->id)->json('responses.0.reply');

        $this->assertStringContainsString('Aún no tienes un boleto', $reply);
        $this->assertStringNotContainsString($foreign->public_url, $reply);
    }

    /**
     * @param  array<string, mixed>  $raffle
     */
    protected function submittedPayment(array $raffle = []): Payment
    {
        $purchase = Purchase::factory()->for($this->customer)
            ->for(Raffle::factory()->published()->create($raffle))
            ->create(['status' => 'payment_submitted']);

        return Payment::factory()->for($purchase)->create(['status' => 'pending_review']);
    }

    protected function ticketFor(Customer $customer): Ticket
    {
        $purchase = Purchase::factory()->for($customer)->for(Raffle::factory()->published()->create())
            ->create(['status' => 'paid', 'paid_at' => now()]);
        $token = fake()->unique()->lexify(str_repeat('?', 40));

        return Ticket::query()->create([
            'purchase_id' => $purchase->id,
            'code' => 'TK-'.$purchase->id,
            'verification_token' => $token,
            'public_url' => route('tickets.show', $token),
            'image_path' => 'tickets/'.$purchase->id.'.png',
            'version' => 1,
            'generated_at' => now(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    protected function state(array $attributes = []): ConversationState
    {
        return ConversationState::factory()->for($this->customer)->create($attributes + [
            'channel' => 'whatsapp',
            'status' => 'main_menu',
            'last_user_message_at' => now(),
        ]);
    }

    protected function outbound()
    {
        return WhatsappMessage::query()->where('customer_id', $this->customer->id)->where('direction', 'outbound');
    }

    protected function sendProof(): string
    {
        return $this->send(['type' => 'image', 'image' => ['id' => 'media-'.fake()->uuid(), 'mime_type' => 'image/jpeg']])->json('responses.0.reply');
    }

    protected function text(string $body): TestResponse
    {
        return $this->send(['type' => 'text', 'text' => ['body' => $body]]);
    }

    protected function button(string $id): TestResponse
    {
        return $this->send(['type' => 'interactive', 'interactive' => ['type' => 'button_reply', 'button_reply' => ['id' => $id, 'title' => 'Ver boleto']]]);
    }

    /**
     * @param  array<string, mixed>  $message
     */
    protected function send(array $message): TestResponse
    {
        return $this->postSignedWhatsappWebhook(['entry' => [['changes' => [['value' => [
            'contacts' => [['wa_id' => '573001112233', 'profile' => ['name' => 'Ana']]],
            'messages' => [$message + ['id' => 'wamid.'.fake()->uuid(), 'from' => '573001112233', 'timestamp' => (string) now()->timestamp]],
        ]]]]]])->assertOk();
    }
}
