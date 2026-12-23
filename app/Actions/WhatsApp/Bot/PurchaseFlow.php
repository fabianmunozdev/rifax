<?php

namespace App\Actions\WhatsApp\Bot;

use App\Actions\Purchases\ReserveNumbersAction;
use App\Actions\Purchases\SelectRandomRaffleNumbersAction;
use App\Models\ConversationState;
use App\Models\Customer;
use App\Models\Raffle;
use App\Models\RafflePickerIntent;
use App\Support\WhatsAppReply;
use InvalidArgumentException;

/**
 * Flujo de compra: elegir rifa, cantidad, modo y números, y reservar.
 */
class PurchaseFlow
{
    /** Pasos de la compra antes de apartar los números. */
    public const STEPS = ['purchase_select_raffle', 'purchase_enter_quantity', 'purchase_choose_mode', 'purchase_select_numbers'];

    public function __construct(
        protected BotMessages $botMessages,
        protected BotRaffles $botRaffles,
        protected ReserveNumbersAction $reserveNumbersAction,
        protected SelectRandomRaffleNumbersAction $selectRandomRaffleNumbersAction,
    ) {}

    /**
     * @param  string|null  $mode  'manual' cuando el cliente ya pidió elegir sus números
     */
    public function start(ConversationState $state, ?string $mode = null): WhatsAppReply|string
    {
        $raffles = $this->botRaffles->getActiveRaffles();
        $this->botRaffles->resetToMainMenu($state);

        if ($raffles->isEmpty()) {
            return $this->botMessages->renderNoActiveRaffle();
        }

        $state->forceFill(['selection_mode' => $mode]);

        if ($raffles->count() > 1) {
            $state->forceFill(['status' => 'purchase_select_raffle'])->save();

            return $this->botMessages->renderRaffleOptions($raffles);
        }

        return $this->askQuantity($state, $raffles->first());
    }

    /**
     * Botones de un paso anterior de la compra ("3", "Aleatorio", "2. Moto"): se
     * retoma ese paso en vez de leerlos como respuesta del paso actual.
     */
    public function handleStepButton(Customer $customer, ConversationState $state, string $text): WhatsAppReply|string|null
    {
        $isQuantity = preg_match('/^CANTIDAD \d+$/', $text) === 1;
        $isMode = in_array($text, ['ELEGIR YO', 'ALEATORIO'], true);
        $isRaffle = preg_match('/^RIFA \d+$/', $text) === 1;

        if ((! $isQuantity && ! $isMode && ! $isRaffle)
            || ! in_array($state->status, ['main_menu', 'info_help', ...self::STEPS], true)) {
            return null;
        }

        if ($isRaffle) {
            return $this->handlePurchaseSelectRaffle($state, $text);
        }

        // Sin la rifa (o sin la cantidad) todavía no se puede responder ese botón: se empieza la compra.
        if ($state->current_raffle_id === null || ($isMode && $state->requested_quantity === null)) {
            return $this->start($state);
        }

        return $isQuantity
            ? $this->handlePurchaseEnterQuantity($state, $text)
            : $this->handlePurchaseChooseMode($customer, $state, $text);
    }

    public function handlePurchaseSelectRaffle(ConversationState $state, string $text): WhatsAppReply|string
    {
        $raffles = $this->botRaffles->getActiveRaffles();

        if ($raffles->count() < 2) {
            return $this->start($state, $state->selection_mode);
        }

        $selected = preg_match('/^(?:RIFA )?(\d{1,3})$/', $text, $matches) === 1 ? $raffles->get(((int) $matches[1]) - 1) : null;

        return $selected instanceof Raffle
            ? $this->askQuantity($state, $selected)
            : $this->botMessages->renderRaffleOptions($raffles);
    }

    protected function askQuantity(ConversationState $state, Raffle $raffle): WhatsAppReply|string
    {
        $state->forceFill([
            'status' => 'purchase_enter_quantity',
            'current_raffle_id' => $raffle->id,
        ])->save();
        $state->setRelation('currentRaffle', $raffle);

        return $this->botMessages->renderQuantityPrompt($raffle);
    }

    public function handlePurchaseEnterQuantity(ConversationState $state, string $text): WhatsAppReply|string
    {
        $raffle = $this->botRaffles->getConversationRaffle($state);

        if ($raffle === null) {
            return $this->start($state);
        }

        // "3", "3 boletas" o "quiero 3"; no "0", "-3" ni "1.5".
        $quantity = preg_match('/^[^\d\-.,]*(\d{1,6})[^\d\-.,]*[.!]?$/u', trim($text), $matches) === 1 ? (int) $matches[1] : 0;
        $max = $raffle->maxHeldNumbersPerCustomer();

        $error = match (true) {
            $quantity < 1 => 'Escribe una cantidad válida en números, *mayor que 0*.',
            $quantity < $raffle->min_numbers_per_purchase => "La cantidad mínima para esta rifa es *{$raffle->min_numbers_per_purchase}*.",
            $quantity > $max => "El máximo por persona en esta rifa es *{$max}*.",
            default => null,
        };

        if ($error !== null) {
            return $this->botMessages->withQuantityButtons($raffle, $error.' ¿Cuántos números quieres?');
        }

        $state->forceFill([
            'status' => 'purchase_choose_mode',
            'requested_quantity' => $quantity,
        ])->save();

        return $state->selection_mode === 'manual'
            ? $this->askNumbers($state, $raffle)
            : $this->botMessages->renderChooseMode($raffle, $quantity, $state->customer);
    }

    protected function askNumbers(ConversationState $state, Raffle $raffle): WhatsAppReply
    {
        $state->forceFill([
            'status' => 'purchase_select_numbers',
            'selection_mode' => 'manual',
        ])->save();

        return $this->botMessages->renderNumberSelectionPrompt($raffle, (int) $state->requested_quantity, $state->customer);
    }

    public function handlePurchaseChooseMode(Customer $customer, ConversationState $state, string $text): WhatsAppReply|string
    {
        $raffle = $this->botRaffles->getConversationRaffle($state);

        if ($raffle === null || $state->requested_quantity === null) {
            return $this->start($state);
        }

        $mode = match (true) {
            $text === '1', str_contains($text, 'ELEGIR'), str_contains($text, 'MANUAL') => 'manual',
            $text === '2', str_contains($text, 'ALEATORI'), str_contains($text, 'AL AZAR') => 'random',
            default => null,
        };

        // El enlace ya está en el chat: también puede escribir los números sin tocar ningún botón.
        if ($mode === null && preg_match('/^\d[\d\s,;]*$/', $text) === 1) {
            return $this->handlePurchaseSelectNumbers($customer, $state, $text);
        }

        if ($mode === null) {
            return $this->botMessages->renderChooseMode($raffle, (int) $state->requested_quantity, $customer);
        }

        if ($mode === 'manual') {
            return $this->askNumbers($state, $raffle);
        }

        try {
            $numbers = $this->selectRandomRaffleNumbersAction->execute($raffle, (int) $state->requested_quantity);
            $purchase = $this->reserveNumbersAction->execute($customer, $raffle, $numbers, 'random');
        } catch (InvalidArgumentException) {
            $state->forceFill(['status' => 'purchase_enter_quantity'])->save();

            return $this->botMessages->withQuantityButtons($raffle, 'No pudimos apartar esa cantidad de números. Prueba con otra cantidad:');
        }

        return $this->botMessages->renderReservationConfirmation($purchase);
    }

    public function handlePurchaseSelectNumbers(Customer $customer, ConversationState $state, string $text): WhatsAppReply|string
    {
        $raffle = $this->botRaffles->getConversationRaffle($state);

        if ($raffle === null || $state->requested_quantity === null) {
            return $this->start($state);
        }

        $quantity = (int) $state->requested_quantity;
        $retry = fn (string $error): WhatsAppReply => $this->botMessages->renderNumberSelectionPrompt($raffle, $quantity, $customer, $error);

        $parsedNumbers = $this->parseManualNumbers($text, $raffle->normalizedNumberDigits());

        if ($parsedNumbers['error'] !== null) {
            return $retry($parsedNumbers['error']);
        }

        $numbers = $parsedNumbers['numbers'];

        if (count($numbers) !== (int) $state->requested_quantity) {
            return $retry("Debes elegir exactamente *{$quantity} número(s)*.".PHP_EOL
                .'Ejemplo: '.$this->botMessages->renderNumberExamples($quantity, $raffle->normalizedNumberDigits()));
        }

        try {
            $purchase = $this->reserveNumbersAction->execute($customer, $raffle, $numbers, 'manual');
        } catch (InvalidArgumentException) {
            return $retry('Uno o más números *ya no están disponibles*. Elige otros:');
        }

        return $this->botMessages->renderReservationConfirmation($purchase);
    }

    public function handlePickerIntent(Customer $customer, ConversationState $state, string $token): WhatsAppReply|string
    {
        $intent = RafflePickerIntent::query()
            ->with('raffle')
            ->where('token', $token)
            ->first();

        if (! $intent instanceof RafflePickerIntent) {
            return 'No encontramos una selección visual válida para continuar. Vuelve al selector y genera una nueva selección.';
        }

        if ($intent->consumed_at !== null) {
            return 'Esta selección visual ya fue usada anteriormente. Si deseas continuar, vuelve al selector y genera una nueva selección.';
        }

        if ($intent->isExpired()) {
            return 'La selección visual ya venció. Vuelve al selector de números y genera una nueva selección para continuar.';
        }

        $raffle = $intent->raffle;

        if (! $raffle instanceof Raffle || $raffle->status !== 'published') {
            return 'La rifa asociada a esta selección ya no está disponible para compra.';
        }

        if ($state->purchase !== null && in_array($state->purchase->status, ['reserved', 'payment_submitted', 'under_review', 'rejected'], true)) {
            return 'Ya tienes una compra en curso. Envía tu comprobante, espera la revisión o escribe *CANCELAR* si deseas liberar tu reserva actual antes de iniciar otra compra.';
        }

        $numbers = collect($intent->selected_numbers_json ?? [])
            ->map(fn (mixed $number): string => (string) $number)
            ->filter()
            ->values()
            ->all();

        if ($numbers === [] || count($numbers) !== $intent->quantity) {
            return 'La selección visual no es válida para continuar. Vuelve al selector y genera una nueva selección.';
        }

        try {
            $purchase = $this->reserveNumbersAction->execute(
                $customer,
                $raffle,
                $numbers,
                'manual',
                $this->buildPickerTraceMetadata($intent)
            );
        } catch (InvalidArgumentException) {
            return 'La disponibilidad de los números seleccionados cambió antes de finalizar la compra. Vuelve al selector visual y elige nuevamente.';
        }

        $intent->forceFill([
            'consumed_at' => now(),
            'consumed_by_customer_id' => $customer->id,
        ])->save();

        return $this->botMessages->renderReservationConfirmation($purchase);
    }

    public function handleExpiredState(ConversationState $state, string $text): WhatsAppReply|string
    {
        if ($text === '1') {
            return $this->start($state);
        }

        return WhatsAppReply::make('Tu reserva *venció* y los números quedaron libres. ¿Quieres comprar de nuevo?', [
            ['id' => 'expired_new_purchase', 'title' => 'Comprar de nuevo'],
            ['id' => 'expired_menu', 'title' => 'Menú'],
        ]);
    }

    /**
     * @return array{numbers: list<string>, error: string|null}
     */
    public function parseManualNumbers(string $text, int $digits): array
    {
        $rawTokens = collect(preg_split('/[\s,;]+/', trim($text)) ?: [])
            ->filter(fn (string $value): bool => $value !== '')
            ->values();

        if ($rawTokens->isEmpty()) {
            return [
                'numbers' => [],
                'error' => 'No identificamos números válidos en tu mensaje.'.PHP_EOL.PHP_EOL
                    .'Toca el botón para elegirlos o escríbelos separados por coma. Ejemplo: '.$this->botMessages->renderNumberExamples(2, $digits),
            ];
        }

        $invalidTokens = $rawTokens
            ->filter(fn (string $value): bool => ! ctype_digit($value) || strlen($value) > $digits)
            ->values()
            ->all();

        if ($invalidTokens !== []) {
            return [
                'numbers' => [],
                'error' => 'Encontramos valores inválidos: '.implode(', ', array_slice($invalidTokens, 0, 5)).'.'.PHP_EOL.PHP_EOL
                    ."Cada número debe contener solo dígitos y tener hasta {$digits} cifra(s)."
                    .PHP_EOL.'Ejemplo: '.$this->botMessages->renderNumberExamples(2, $digits),
            ];
        }

        $numbers = $this->botMessages->extractNumbers($rawTokens->implode(','), $digits);
        $duplicates = collect($numbers)
            ->countBy()
            ->filter(fn (int $count): bool => $count > 1)
            ->keys()
            ->values()
            ->all();

        if ($duplicates !== []) {
            return [
                'numbers' => [],
                'error' => 'No puedes repetir números en la misma compra. Duplicados detectados: '.implode(', ', array_slice($duplicates, 0, 5)).'.',
            ];
        }

        return [
            'numbers' => $numbers,
            'error' => null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function buildPickerTraceMetadata(RafflePickerIntent $intent): array
    {
        $trace = collect($intent->metadata_json ?? [])
            ->filter(function (mixed $value): bool {
                if (is_array($value)) {
                    return $value !== [];
                }

                return $value !== null && $value !== '';
            })
            ->all();

        return [
            'picker_trace' => array_merge($trace, [
                'source' => $intent->source ?: 'picker_direct',
                'intent_token' => $intent->token,
                'quantity' => $intent->quantity,
                'selected_numbers' => $intent->selected_numbers_json ?? [],
            ]),
        ];
    }
}
