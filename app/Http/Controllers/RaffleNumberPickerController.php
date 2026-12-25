<?php

namespace App\Http\Controllers;

use App\Actions\Purchases\TrackPurchaseAttemptAction;
use App\Models\CompanySetting;
use App\Models\ConversationState;
use App\Models\Customer;
use App\Models\Purchase;
use App\Models\Raffle;
use App\Models\RafflePickerIntent;
use App\Support\PickerAuthToken;
use App\Support\PickerPurchaseOrchestrator;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use InvalidArgumentException;

class RaffleNumberPickerController extends Controller
{
    protected const NUMBER_PICKER_PAGE_SIZE = 240;

    /**
     * "Elegir yo" abre esta página sin pasar por el bot: aquí se anota que el cliente ya está escogiendo.
     */
    protected function markChoosingNumbers(Customer $customer, Raffle $raffle): void
    {
        $state = ConversationState::query()
            ->where(['customer_id' => $customer->id, 'channel' => 'whatsapp', 'status' => 'purchase_choose_mode', 'current_raffle_id' => $raffle->id])
            ->first();

        if ($state !== null) {
            $state->forceFill(['status' => 'purchase_select_numbers'])->save();
            app(TrackPurchaseAttemptAction::class)->fromConversation($state);
        }
    }

    public function show(Request $request, Raffle $raffle): View
    {
        abort_unless($raffle->salesAreOpen(), 404);

        $trace = $this->resolvePickerTrace($request);
        $quantity = min(
            $raffle->maxHeldNumbersPerCustomer(),
            max($raffle->min_numbers_per_purchase, (int) $request->integer('quantity', $raffle->min_numbers_per_purchase)),
        );
        $company = CompanySetting::query()->first();
        $botPhone = $company?->whatsapp_bot_phone;
        $initialChunk = $this->fetchNumberChunk($raffle);

        $pickerTokenRaw = (string) $request->query('pt', '');
        $pickerCustomer = null;
        $pickerAuthError = null;
        if ($pickerTokenRaw !== '') {
            $pickerCustomer = PickerAuthToken::verify($pickerTokenRaw);
            if (! $pickerCustomer instanceof Customer) {
                $pickerAuthError = 'Puedes escoger tus números aquí y continuar por WhatsApp, o escribir COMPRAR al bot para recibir un enlace nuevo.';
            } else {
                $this->markChoosingNumbers($pickerCustomer, $raffle);
            }
        }

        $confirmUrl = $pickerCustomer instanceof Customer
            ? route('raffles.number-picker.confirm', array_filter([
                'raffle' => $raffle->slug,
                'pt' => $pickerTokenRaw,
                'source' => $trace['source'],
                'utm_source' => $trace['utm_source'],
                'utm_medium' => $trace['utm_medium'],
                'utm_campaign' => $trace['utm_campaign'],
                'utm_content' => $trace['utm_content'],
                'utm_term' => $trace['utm_term'],
            ], fn (mixed $value): bool => $value !== null && $value !== ''))
            : null;

        $raffle->loadMissing('earlyPrizes.winnerPurchase.customer');

        return view('raffles.number-picker', [
            'raffle' => $raffle,
            'company' => $company,
            'numbers' => $initialChunk['items'],
            'quantity' => $quantity,
            // Desde el bot la cantidad ya se eligió en el chat; por la web se decide aquí.
            'minQuantity' => $pickerCustomer instanceof Customer ? $quantity : max(1, (int) $raffle->min_numbers_per_purchase),
            'maxQuantity' => $pickerCustomer instanceof Customer ? $quantity : $raffle->maxHeldNumbersPerCustomer(),
            'digits' => $raffle->normalizedNumberDigits(),
            'botPhone' => $botPhone,
            'botPhoneDigits' => $this->normalizePhoneDigits($botPhone),
            'numbersFeedUrl' => route('raffles.number-picker.numbers', [
                'raffle' => $raffle->slug,
            ]),
            'numbersNextCursor' => $initialChunk['next_cursor'],
            'pickerIntentUrl' => route('raffles.number-picker.intents', array_filter([
                'raffle' => $raffle->slug,
                'source' => $trace['source'],
                'utm_source' => $trace['utm_source'],
                'utm_medium' => $trace['utm_medium'],
                'utm_campaign' => $trace['utm_campaign'],
                'utm_content' => $trace['utm_content'],
                'utm_term' => $trace['utm_term'],
            ], fn (mixed $value): bool => $value !== null && $value !== '')),
            'pickerConfirmUrl' => $confirmUrl,
            'pickerAuthCustomer' => $pickerCustomer,
            'pickerAuthError' => $pickerAuthError,
            'pickerTrace' => $trace,
        ]);
    }

    public function numbers(Request $request, Raffle $raffle): JsonResponse
    {
        abort_unless($raffle->salesAreOpen(), 404);

        $validator = Validator::make($request->query(), [
            'cursor' => ['nullable', 'string', 'max:32'],
            'search' => ['nullable', 'string', 'max:32'],
            'per_page' => ['nullable', 'integer', 'min:24', 'max:400'],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => 'Los parámetros de carga de números no son válidos.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $validated = $validator->validated();

        $chunk = $this->fetchNumberChunk(
            $raffle,
            cursor: Arr::get($validated, 'cursor'),
            search: Arr::get($validated, 'search'),
            perPage: (int) ($validated['per_page'] ?? self::NUMBER_PICKER_PAGE_SIZE),
        );

        return response()->json($chunk);
    }

    public function store(Request $request, Raffle $raffle): JsonResponse
    {
        if (! $raffle->salesAreOpen()) {
            return response()->json([
                'message' => 'Esta rifa ya cerro ventas porque alcanzo la hora programada del sorteo.',
            ], 422);
        }

        $validated = $request->validate([
            'quantity' => ['required', 'integer', 'min:1'],
            'selected_numbers' => ['required', 'array', 'min:1'],
            'selected_numbers.*' => ['required', 'string'],
            'trace' => ['nullable', 'array'],
            'trace.source' => ['nullable', 'string', 'max:100'],
            'trace.referrer_url' => ['nullable', 'string', 'max:2048'],
            'trace.picker_page_url' => ['nullable', 'string', 'max:2048'],
            'trace.utm_source' => ['nullable', 'string', 'max:255'],
            'trace.utm_medium' => ['nullable', 'string', 'max:255'],
            'trace.utm_campaign' => ['nullable', 'string', 'max:255'],
            'trace.utm_content' => ['nullable', 'string', 'max:255'],
            'trace.utm_term' => ['nullable', 'string', 'max:255'],
        ]);

        $quantity = max($raffle->min_numbers_per_purchase, (int) $validated['quantity']);

        if ($quantity > $raffle->maxHeldNumbersPerCustomer()) {
            return response()->json([
                'message' => "El máximo por persona en esta rifa es {$raffle->maxHeldNumbersPerCustomer()} número(s).",
            ], 422);
        }
        $digits = $raffle->normalizedNumberDigits();
        $selectedNumbers = collect($validated['selected_numbers'])
            ->map(fn (string $number): string => trim($number))
            ->filter()
            ->values();

        if ($selectedNumbers->count() !== $quantity) {
            return response()->json([
                'message' => "Debes seleccionar exactamente {$quantity} número(s) para continuar.",
            ], 422);
        }

        $invalidNumbers = $selectedNumbers
            ->filter(fn (string $number): bool => ! ctype_digit($number) || strlen($number) !== $digits)
            ->values()
            ->all();

        if ($invalidNumbers !== []) {
            return response()->json([
                'message' => "La selección contiene números inválidos. Cada número debe tener exactamente {$digits} cifra(s).",
            ], 422);
        }

        if ($selectedNumbers->unique()->count() !== $selectedNumbers->count()) {
            return response()->json([
                'message' => 'No puedes repetir números en la misma selección.',
            ], 422);
        }

        $raffleNumbers = $raffle->numbers()
            ->whereIn('number', $selectedNumbers->all())
            ->get(['number', 'status'])
            ->keyBy('number');

        if ($raffleNumbers->count() !== $selectedNumbers->count()) {
            return response()->json([
                'message' => 'Uno o más números ya no existen en el catálogo de esta rifa.',
            ], 422);
        }

        $unavailableNumbers = $raffleNumbers
            ->filter(fn ($raffleNumber): bool => $raffleNumber->status !== 'available')
            ->keys()
            ->values()
            ->all();

        if ($unavailableNumbers !== []) {
            return response()->json([
                'message' => 'Uno o más números ya no están disponibles. Actualiza la página y elige nuevamente.',
            ], 422);
        }

        $trace = $this->resolvePickerTrace($request, Arr::get($validated, 'trace', []));

        $intent = RafflePickerIntent::query()->create([
            'raffle_id' => $raffle->id,
            'token' => $this->generateUniqueIntentToken(),
            'quantity' => $quantity,
            'source' => $trace['source'],
            'selected_numbers_json' => $selectedNumbers->all(),
            'metadata_json' => $this->formatPickerIntentMetadata($trace),
            'expires_at' => now()->addMinutes(10),
        ]);

        return response()->json([
            'token' => $intent->token,
            'whatsapp_message' => $this->buildPickerWhatsappMessage($raffle, $intent),
            'expires_at' => $intent->expires_at?->toIso8601String(),
        ]);
    }

    public function confirm(Request $request, Raffle $raffle): JsonResponse
    {
        $throttleKey = 'picker-confirm|ip:'.$request->ip();
        if (RateLimiter::tooManyAttempts($throttleKey, 8)) {
            return response()->json([
                'message' => 'Estamos procesando muchas solicitudes. Intenta nuevamente en 60 segundos.',
                'retry_after' => RateLimiter::availableIn($throttleKey),
            ], 429);
        }
        RateLimiter::hit($throttleKey, 60);

        if (! $raffle->salesAreOpen()) {
            return response()->json([
                'message' => 'Esta rifa ya cerro ventas porque alcanzo la hora programada del sorteo.',
            ], 422);
        }

        $pickerTokenRaw = (string) $request->query('pt', '');
        if ($pickerTokenRaw === '') {
            $pickerTokenRaw = (string) $request->input('pt', '');
        }

        $customer = $pickerTokenRaw !== '' ? PickerAuthToken::verify($pickerTokenRaw) : null;
        if (! $customer instanceof Customer) {
            return response()->json([
                'message' => 'El enlace de confirmación es inválido o ya expiró. Por favor vuelve al chat de WhatsApp y usa el enlace más reciente.',
                'fallback_legacy' => true,
            ], 422);
        }

        $validated = $request->validate([
            'quantity' => ['required', 'integer', 'min:1'],
            'selected_numbers' => ['required', 'array', 'min:1'],
            'selected_numbers.*' => ['required', 'string'],
            'trace' => ['nullable', 'array'],
            'trace.source' => ['nullable', 'string', 'max:100'],
            'trace.referrer_url' => ['nullable', 'string', 'max:2048'],
            'trace.picker_page_url' => ['nullable', 'string', 'max:2048'],
            'trace.utm_source' => ['nullable', 'string', 'max:255'],
            'trace.utm_medium' => ['nullable', 'string', 'max:255'],
            'trace.utm_campaign' => ['nullable', 'string', 'max:255'],
            'trace.utm_content' => ['nullable', 'string', 'max:255'],
            'trace.utm_term' => ['nullable', 'string', 'max:255'],
            'intent_token' => ['nullable', 'string', 'max:32'],
        ]);

        $quantity = max($raffle->min_numbers_per_purchase, (int) $validated['quantity']);

        if ($quantity > $raffle->maxHeldNumbersPerCustomer()) {
            return response()->json([
                'message' => "El máximo por persona en esta rifa es {$raffle->maxHeldNumbersPerCustomer()} número(s).",
            ], 422);
        }
        $digits = $raffle->normalizedNumberDigits();
        $selectedNumbers = collect($validated['selected_numbers'])
            ->map(fn (string $n): string => trim($n))
            ->filter()
            ->values();

        if ($selectedNumbers->count() !== $quantity) {
            return response()->json([
                'message' => "Debes seleccionar exactamente {$quantity} número(s) para continuar.",
            ], 422);
        }

        $invalidNumbers = $selectedNumbers
            ->filter(fn (string $n): bool => ! ctype_digit($n) || strlen($n) !== $digits)
            ->values()
            ->all();
        if ($invalidNumbers !== []) {
            return response()->json([
                'message' => "La selección contiene números inválidos. Cada número debe tener exactamente {$digits} cifra(s).",
            ], 422);
        }
        if ($selectedNumbers->unique()->count() !== $selectedNumbers->count()) {
            return response()->json([
                'message' => 'No puedes repetir números en la misma selección.',
            ], 422);
        }

        $raffleNumbers = $raffle->numbers()
            ->whereIn('number', $selectedNumbers->all())
            ->get(['number', 'status'])
            ->keyBy('number');
        if ($raffleNumbers->count() !== $selectedNumbers->count()) {
            return response()->json([
                'message' => 'Uno o más números ya no existen en el catálogo de esta rifa.',
            ], 422);
        }

        $unavailableNumbers = $raffleNumbers
            ->filter(fn ($r): bool => $r->status !== 'available')
            ->keys()
            ->values()
            ->all();
        if ($unavailableNumbers !== []) {
            return response()->json([
                'message' => 'Uno o más números ya no están disponibles. Actualiza la página y elige nuevamente.',
            ], 422);
        }

        $trace = $this->resolvePickerTrace($request, Arr::get($validated, 'trace', []));

        try {
            DB::beginTransaction();

            $intent = RafflePickerIntent::query()->create([
                'raffle_id' => $raffle->id,
                'token' => isset($validated['intent_token']) && is_string($validated['intent_token']) && $validated['intent_token'] !== ''
                    ? $validated['intent_token']
                    : $this->generateUniqueIntentToken(),
                'quantity' => $quantity,
                'source' => $trace['source'],
                'selected_numbers_json' => $selectedNumbers->all(),
                'metadata_json' => $this->formatPickerIntentMetadata($trace),
                'expires_at' => now()->addMinutes(10),
            ]);

            $result = PickerPurchaseOrchestrator::confirmFromIntent(
                customer: $customer,
                raffle: $raffle,
                intent: $intent,
                numbers: $selectedNumbers->all(),
            );

            DB::commit();
        } catch (InvalidArgumentException $e) {
            DB::rollBack();

            // El código por WhatsApp fallaría por la misma razón: se explica aquí.
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            DB::rollBack();
            report($e);

            return response()->json([
                'message' => 'No pudimos confirmar tu reserva en este momento. Intenta nuevamente, o usa el botón para abrir WhatsApp y confirmar manualmente.',
                'fallback_legacy' => true,
                'debug' => app()->hasDebugModeEnabled() ? $e->getMessage() : null,
            ], 500);
        }

        /** @var Purchase|null $purchase */
        $purchase = $result['purchase'] ?? null;
        if (! $purchase instanceof Purchase || ! $purchase->exists) {
            return response()->json([
                'message' => 'No pudimos confirmar tu reserva en este momento. Intenta nuevamente, o usa el botón para abrir WhatsApp y confirmar manualmente.',
                'fallback_legacy' => true,
            ], 500);
        }

        $outboundSent = (bool) ($result['outbound_sent'] ?? false);
        $outboundError = isset($result['outbound_error']) && is_string($result['outbound_error']) ? $result['outbound_error'] : null;

        $redirect = $this->buildConfirmedRedirectUrl($raffle, $selectedNumbers->all(), $purchase, $outboundSent);

        $body = [
            'ok' => true,
            'purchase_id' => $purchase->id,
            'reservation_id' => $purchase->reservation_id,
            'reserved_numbers' => $selectedNumbers->all(),
            'total_amount' => $purchase->total_amount,
            'reserved_until' => $purchase->reserved_until?->toIso8601String(),
            'outbound_sent' => $outboundSent,
            'outbound_status' => (string) ($result['outbound_status'] ?? ''),
            'fallback_legacy' => ! $outboundSent,
            'message' => $outboundSent
                ? '¡Reserva confirmada! Revisa tu WhatsApp, ya te enviamos la confirmación y los datos de pago.'
                : 'Tu reserva fue creada correctamente, pero no pudimos enviarte el mensaje por WhatsApp en este momento. Por favor usa el botón para continuar el proceso por WhatsApp.',
            ...$redirect,
        ];
        if ($outboundError !== null && $outboundError !== '') {
            $body['outbound_error'] = $outboundError;
        }

        return response()->json($body, 200);
    }

    public function confirmed(Request $request, Raffle $raffle): View
    {
        if (! URL::hasValidSignature($request)) {
            abort(403, 'Enlace de confirmación inválido. Vuelve a intentar la selección desde el bot de WhatsApp.');
        }

        $validated = $request->validate([
            'numbers' => ['required', 'array', 'min:1'],
            'numbers.*' => ['required', 'string'],
            'amount' => ['nullable', 'numeric', 'min:0'],
            'unit' => ['nullable', 'numeric', 'min:0'],
            'until' => ['nullable', 'string', 'max:80'],
            'sent' => ['nullable', 'boolean'],
            'ref' => ['nullable', 'string', 'max:64'],
            'phone' => ['nullable', 'string', 'max:32'],
        ]);

        $numbers = array_values(array_filter(array_map('strval', $validated['numbers'])));
        $company = CompanySetting::query()->first();
        $botPhoneDigits = $this->normalizePhoneDigits($company?->whatsapp_bot_phone);

        // Si el mensaje no salió, el saludo hace que el bot responda con los datos de pago.
        $messageSent = (bool) ($validated['sent'] ?? true);
        $whatsappOpenUrl = $botPhoneDigits !== null
            ? 'https://wa.me/'.$botPhoneDigits.($messageSent ? '' : '?text=Hola')
            : '';

        $reservedUntilIso = null;
        $reservedUntilAbsolute = null;
        if (isset($validated['until']) && is_string($validated['until']) && $validated['until'] !== '') {
            try {
                $dt = Carbon::parse($validated['until'])->tz('America/Bogota');
                if ($dt->getTimestamp() > now()->getTimestamp()) {
                    $reservedUntilIso = $dt->toIso8601String();
                    $hour12 = $dt->format('g');
                    $minutes = $dt->format('i');
                    $ampm = $dt->format('A') === 'AM' ? 'a. m.' : 'p. m.';
                    $reservedUntilAbsolute = "{$hour12}:{$minutes} {$ampm}";
                }
            } catch (\Throwable) {
                $reservedUntilIso = null;
                $reservedUntilAbsolute = null;
            }
        }

        return view('raffles.number-picker-confirmed', [
            'raffle' => $raffle,
            'company' => $company,
            'reservedNumbers' => $numbers,
            'totalAmount' => isset($validated['amount']) ? (float) $validated['amount'] : null,
            'unitPrice' => isset($validated['unit']) ? (float) $validated['unit'] : null,
            'reservedUntilText' => isset($validated['until']) && is_string($validated['until']) ? (string) $validated['until'] : null,
            'reservedUntilIso' => $reservedUntilIso,
            'reservedUntilAbsolute' => $reservedUntilAbsolute,
            'messageSent' => $messageSent,
            'referenceLabel' => isset($validated['ref']) && is_string($validated['ref']) ? (string) $validated['ref'] : null,
            'whatsappOpenUrl' => $whatsappOpenUrl,
        ]);
    }

    /**
     * @param  list<string>  $numbers
     * @return array{redirect_url:string}
     */
    protected function buildConfirmedRedirectUrl(Raffle $raffle, array $numbers, ?Purchase $purchase, bool $messageSent): array
    {
        $params = [
            'numbers' => array_values(array_map('strval', $numbers)),
            'sent' => $messageSent ? '1' : '0',
        ];

        if ($purchase instanceof Purchase && $purchase->exists) {
            $params['amount'] = (string) $purchase->total_amount;
            $params['unit'] = (string) $purchase->unit_price;
            if ($purchase->reserved_until !== null) {
                try {
                    $until = $purchase->reserved_until->tz('America/Bogota');
                    $params['until'] = $until->toIso8601String();
                } catch (\Throwable) {
                    $params['until'] = $purchase->reserved_until->toIso8601String();
                }
            }
            $params['ref'] = $purchase->referenceCode();
        }

        $customerPhone = $purchase?->customer?->phone;
        if (is_string($customerPhone) && $customerPhone !== '') {
            $digits = preg_replace('/\D+/', '', $customerPhone) ?: '';
            if ($digits !== '') {
                $params['phone'] = $digits;
            }
        }

        return [
            'redirect_url' => URL::temporarySignedRoute(
                'raffles.number-picker.confirmed',
                now()->addMinutes(60),
                array_merge(['raffle' => $raffle->slug], $params)
            ),
        ];
    }

    protected function normalizePhoneDigits(?string $phone): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $phone) ?: null;

        return blank($digits) ? null : $digits;
    }

    protected function generateUniqueIntentToken(): string
    {
        do {
            $token = Str::upper(Str::random(10));
        } while (RafflePickerIntent::query()->where('token', $token)->exists());

        return $token;
    }

    protected function buildPickerWhatsappMessage(Raffle $raffle, RafflePickerIntent $intent): string
    {
        return "Ya seleccioné mis números y quiero continuar, el código de mi selección es: PICKER {$intent->token}".PHP_EOL
            ."Rifa: {$raffle->title}".PHP_EOL
            .'Por favor, no modifiques este mensaje para continuar con la compra.';
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{source: string, referrer_url: string|null, picker_page_url: string|null, utm_source: string|null, utm_medium: string|null, utm_campaign: string|null, utm_content: string|null, utm_term: string|null}
     */
    protected function resolvePickerTrace(Request $request, array $input = []): array
    {
        return [
            'source' => $this->normalizePickerSource((string) ($input['source'] ?? $request->query('source', 'picker_direct'))),
            'referrer_url' => $this->withoutCustomerToken($this->sanitizeNullableString($input['referrer_url'] ?? $request->headers->get('referer'))),
            'picker_page_url' => $this->withoutCustomerToken($this->sanitizeNullableString($input['picker_page_url'] ?? $request->fullUrl())),
            'utm_source' => $this->sanitizeNullableString($input['utm_source'] ?? $request->query('utm_source')),
            'utm_medium' => $this->sanitizeNullableString($input['utm_medium'] ?? $request->query('utm_medium')),
            'utm_campaign' => $this->sanitizeNullableString($input['utm_campaign'] ?? $request->query('utm_campaign')),
            'utm_content' => $this->sanitizeNullableString($input['utm_content'] ?? $request->query('utm_content')),
            'utm_term' => $this->sanitizeNullableString($input['utm_term'] ?? $request->query('utm_term')),
        ];
    }

    /**
     * @param  array{source: string, referrer_url: string|null, picker_page_url: string|null, utm_source: string|null, utm_medium: string|null, utm_campaign: string|null, utm_content: string|null, utm_term: string|null}  $trace
     * @return array<string, mixed>|null
     */
    protected function formatPickerIntentMetadata(array $trace): ?array
    {
        $metadata = collect($trace)
            ->except('source')
            ->filter(function (mixed $value): bool {
                if (is_array($value)) {
                    return $value !== [];
                }

                return $value !== null && $value !== '';
            })
            ->all();

        return $metadata !== [] ? $metadata : null;
    }

    protected function normalizePickerSource(string $source): string
    {
        $normalized = Str::of($source)
            ->trim()
            ->lower()
            ->replaceMatches('/[^a-z0-9_]+/', '_')
            ->trim('_')
            ->value();

        return $normalized !== '' ? $normalized : 'picker_direct';
    }

    /**
     * El enlace personal del cliente no se guarda con la compra.
     */
    protected function withoutCustomerToken(?string $url): ?string
    {
        return $url === null ? null : preg_replace('/([?&])pt=[^&#]*/', '$1', $url);
    }

    protected function sanitizeNullableString(mixed $value): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }

        $normalized = trim((string) $value);

        return $normalized !== '' ? $normalized : null;
    }

    /**
     * @return array{items: array<int, array{number: string, status: string, status_label: string, selectable: bool}>, next_cursor: string|null}
     */
    protected function fetchNumberChunk(
        Raffle $raffle,
        ?string $cursor = null,
        ?string $search = null,
        int $perPage = self::NUMBER_PICKER_PAGE_SIZE,
    ): array {
        $query = $raffle->numbers()
            ->orderBy('number');

        if (filled($search)) {
            $query->where('number', 'like', '%'.trim((string) $search).'%');
        }

        if (filled($cursor)) {
            $query->where('number', '>', trim((string) $cursor));
        }

        $items = $query
            ->limit($perPage + 1)
            ->get(['number', 'status']);

        $hasMore = $items->count() > $perPage;
        $pageItems = $items->take($perPage)->values();
        $nextCursor = $hasMore ? (string) $pageItems->last()->number : null;

        return [
            'items' => $pageItems
                ->map(fn ($number): array => [
                    'number' => $number->number,
                    'status' => $number->status,
                    'status_label' => match ($number->status) {
                        'reserved' => 'Reservado',
                        'paid' => 'Pagado',
                        'winner' => 'Ganador',
                        default => 'Disponible',
                    },
                    'selectable' => $number->status === 'available',
                ])
                ->all(),
            'next_cursor' => $nextCursor,
        ];
    }
}
