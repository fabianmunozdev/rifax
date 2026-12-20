<?php

namespace App\Actions\WhatsApp\Bot;

use App\Actions\Content\ResolvePublishedContentAction;
use App\Models\ConversationState;
use App\Models\Customer;
use App\Models\PaymentMethod;
use App\Models\Purchase;
use App\Models\Raffle;
use App\Models\RaffleInterest;
use App\Support\PickerAuthToken;
use App\Support\WhatsAppReply;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Textos y botones que envía el bot (menús, instrucciones de pago, información de rifas).
 */
class BotMessages
{
    /** Se muestra al pedir los datos: enviarlos es la autorización, y el mensaje queda como evidencia. */
    public const DATA_CONSENT_NOTICE = 'Al enviar tus datos autorizas su tratamiento para gestionar tu participación. Puedes consultar la política en el menú, opción 6.';

    public const NOT_UNDERSTOOD = 'No entendí tu mensaje. Elige una opción:';

    public const BUY_BUTTON = ['id' => 'start_purchase', 'title' => 'Comprar boletos'];

    public const MENU_BUTTON = ['id' => 'main_menu', 'title' => 'Menú'];

    public const LEGAL_BUTTON = ['id' => 'legal_info', 'title' => 'Términos y datos'];

    /** Si el menú principal debe abrir con el saludo (solo al inicio de una conversación). */
    protected bool $greet = true;

    public function __construct(
        protected BotRaffles $botRaffles,
        protected ResolvePublishedContentAction $resolvePublishedContentAction,
    ) {}

    public function setGreeting(bool $greet): void
    {
        $this->greet = $greet;
    }

    /**
     * Primer paso de la conversación, y a donde vuelve el bot cuando no entiende.
     */
    public function renderWelcome(?string $body = null): WhatsAppReply
    {
        $body ??= $this->greet
            ? $this->resolvePublishedContentAction->byKey(
                'system.menu.welcome',
                [],
                'Hola, soy el asistente de '.config('app.name').'. Elige una opción:',
            )
            : '¿Qué quieres hacer?';

        return WhatsAppReply::make($body, [self::BUY_BUTTON, self::MENU_BUTTON]);
    }

    public function renderCollectNamePrompt(bool $withConsentNotice = true): WhatsAppReply|string
    {
        return 'Para generar tu boleto, responde con tu nombre y apellido.'
            .($withConsentNotice ? PHP_EOL.PHP_EOL.self::DATA_CONSENT_NOTICE : '');
    }

    public function renderCollectDocumentPrompt(bool $withConsentNotice = false): WhatsAppReply|string
    {
        return 'Ahora responde con tu número de cédula (solo números).'
            .($withConsentNotice ? PHP_EOL.PHP_EOL.self::DATA_CONSENT_NOTICE : '');
    }

    /**
     * @return list<string>
     */
    public function extractNumbers(string $text, int $digits): array
    {
        return collect(preg_split('/[\s,;]+/', trim($text)) ?: [])
            ->filter()
            ->map(function (string $value) use ($digits): string {
                return str_pad($value, $digits, '0', STR_PAD_LEFT);
            })
            ->values()
            ->all();
    }

    public function renderMainMenu(): WhatsAppReply|string
    {
        $body = 'Elige una opción:'.PHP_EOL
            .'1. Comprar boletos'.PHP_EOL
            .'2. Elegir mis números'.PHP_EOL
            .'3. Mis compras'.PHP_EOL
            .'4. Fecha del sorteo'.PHP_EOL
            .'5. Próxima rifa'.PHP_EOL
            .'6. Términos y datos'.PHP_EOL
            .'7. Ayuda';

        return WhatsAppReply::make($body, [
            self::BUY_BUTTON,
            ['id' => 'menu_3', 'title' => 'Mis compras'],
            ['id' => 'menu_7', 'title' => 'Ayuda'],
        ]);
    }

    public function renderNoActiveRaffle(): WhatsAppReply
    {
        return WhatsAppReply::make('Ahora mismo no tenemos una rifa a la venta.', [
            ['id' => 'menu_5', 'title' => 'Próxima rifa'],
            self::MENU_BUTTON,
        ]);
    }

    /**
     * @param  Collection<int, Raffle>  $raffles
     */
    public function renderRaffleOptions(Collection $raffles): WhatsAppReply|string
    {
        $raffles = $raffles->values();
        $options = $raffles
            ->map(fn (Raffle $raffle, int $index): string => ($index + 1).'. '.$raffle->title.PHP_EOL
                .'   '.$this->formatMoneyWithoutDecimals($raffle->price_per_number).' por número. '
                .$this->formatRaffleDrawDate($raffle))
            ->implode(PHP_EOL);

        return WhatsAppReply::make(
            '¿En cuál rifa quieres participar?'.PHP_EOL.PHP_EOL.$options
                .($raffles->count() > 3 ? PHP_EOL.PHP_EOL.'Responde con el número de la rifa.' : ''),
            $raffles->count() > 3 ? [] : $raffles
                ->map(fn (Raffle $raffle, int $index): array => ['id' => 'raffle_'.($index + 1), 'title' => ($index + 1).'. '.$raffle->title])
                ->all(),
        );
    }

    /**
     * La rifa y la cantidad van en un solo mensaje. Los botones parten del mínimo de la rifa.
     */
    public function renderQuantityPrompt(Raffle $raffle): WhatsAppReply|string
    {
        return $this->withQuantityButtons(
            $raffle,
            $raffle->title.PHP_EOL
                .'Valor por número: '.$this->formatMoneyWithoutDecimals($raffle->price_per_number).PHP_EOL
                .$this->formatLotteryReference($raffle).PHP_EOL
                .'Fecha: '.$this->formatRaffleDrawDate($raffle).PHP_EOL.PHP_EOL
                .'¿Cuántos números quieres? Toca una opción.',
        );
    }

    public function withQuantityButtons(Raffle $raffle, string $body): WhatsAppReply
    {
        $min = max(1, (int) $raffle->min_numbers_per_purchase);
        $max = $raffle->maxHeldNumbersPerCustomer();

        return WhatsAppReply::make($body, collect(range($min, $min + 2))
            ->filter(fn (int $quantity): bool => $quantity <= $max)
            ->map(fn (int $quantity): array => ['id' => 'qty_'.$quantity, 'title' => (string) $quantity])
            ->values()
            ->all());
    }

    public function renderChooseMode(): WhatsAppReply|string
    {
        return WhatsAppReply::make('¿Cómo quieres tus números?', [
            ['id' => 'mode_manual', 'title' => 'Elegir yo'],
            ['id' => 'mode_random', 'title' => 'Aleatorio'],
        ]);
    }

    public function renderNumberSelectionPrompt(Raffle $raffle, int $quantity, ?Customer $customer = null, ?string $body = null): WhatsAppReply
    {
        $query = [
            'raffle' => $raffle->slug,
            'quantity' => $quantity,
            'source' => 'whatsapp_manual_prompt',
        ];
        // También sin teléfono: quien usa nombre de usuario en WhatsApp solo tiene su identificador de Meta.
        if ($customer instanceof Customer) {
            $query['pt'] = PickerAuthToken::generate($customer);
        }
        $pickerUrl = route('raffles.number-picker', $query);

        $body ??= $quantity === 1 ? 'Escoge tu número:' : "Escoge tus {$quantity} números:";

        return WhatsAppReply::link($body, 'Elegir números', $pickerUrl);
    }

    public function renderNumberExamples(int $quantity, int $digits): WhatsAppReply|string
    {
        $count = max(2, min($quantity, 3));

        return collect(range(1, $count))
            ->map(fn (int $value): string => str_pad((string) $value, $digits, '0', STR_PAD_LEFT))
            ->implode(',');
    }

    public function renderReservationConfirmation(Purchase $purchase): WhatsAppReply
    {
        $reservedNumbers = $purchase->numbers->pluck('number')->implode(', ');
        $paymentInstructions = $this->renderPaymentInstructionsList($purchase);

        $message = 'Listo. Tu reserva fue creada correctamente.'.PHP_EOL.PHP_EOL
            .'Números reservados: '.$this->bold($reservedNumbers).PHP_EOL
            .'Código de tu compra: '.$purchase->referenceCode().PHP_EOL
            .'Total a pagar: '.$this->formatMoneyWithoutDecimals($purchase->total_amount).PHP_EOL
            .$this->renderReservationWindowMessage($purchase);

        if ($paymentInstructions !== '') {
            $message .= PHP_EOL.PHP_EOL
                .'Opciones de pago disponibles:'.PHP_EOL.PHP_EOL
                .$paymentInstructions;
        }

        $body = $message.PHP_EOL.PHP_EOL
            .'Después de pagar, envía una foto clara del comprobante por este chat para continuar.'.PHP_EOL.PHP_EOL
            .'Al pagar aceptas los términos y el tratamiento de tus datos. Consúltalos en el menú, opción 6.';

        return WhatsAppReply::make($body, []);
    }

    /**
     * Negrita de WhatsApp: *texto*. Un asterisco dentro del texto la rompería.
     */
    protected function bold(string $text): string
    {
        return '*'.trim(str_replace('*', '', $text)).'*';
    }

    public function renderReservationWindowMessage(Purchase $purchase): WhatsAppReply|string
    {
        $purchase->loadMissing('raffle');

        $minutes = $purchase->raffle?->reservation_timeout_minutes;

        if (! is_int($minutes) || $minutes < 1) {
            $minutes = $purchase->reserved_until?->diffInMinutes(now());
        }

        if (! is_int($minutes) || $minutes < 1) {
            return 'Tu reserva quedará activa por tiempo limitado.';
        }

        $minuteLabel = $minutes === 1 ? 'minuto' : 'minutos';

        return "Tienes {$minutes} {$minuteLabel} para enviar tu comprobante de pago antes de que los números sean liberados nuevamente.";
    }

    public function renderPaymentWaitingReminder(?Purchase $purchase, string $intro = 'Aún estamos esperando tu comprobante de pago.'): WhatsAppReply
    {
        $body = (! $purchase instanceof Purchase)
            ? 'Envía tu comprobante de pago por imagen en este chat para continuar.'
            : (function () use ($purchase, $intro): string {
                $paymentInstructions = $this->renderPaymentInstructionsList($purchase);
                if ($paymentInstructions === '') {
                    return $intro.' Envía una foto clara del comprobante por este chat.';
                }

                return $intro.PHP_EOL.PHP_EOL
                    .'Te recuerdo las opciones de pago disponibles para esta compra:'.PHP_EOL.PHP_EOL
                    .$paymentInstructions.PHP_EOL.PHP_EOL
                    .'Cuando completes el pago, envía una foto clara del comprobante por este chat.';
            })();

        return WhatsAppReply::make($body, [
            ['id' => 'payment_help', 'title' => 'Ayuda'],
            ['id' => 'payment_menu', 'title' => 'Menú'],
        ]);
    }

    public function renderPaymentInstructionsList(Purchase $purchase): WhatsAppReply|string
    {
        $snapshot = collect($purchase->payment_instructions_snapshot ?? [])
            ->map(function (mixed $method, int $index): ?string {
                if (! is_array($method)) {
                    return null;
                }

                return $this->renderPaymentInstructionEntry($method, $index + 1);
            })
            ->filter()
            ->values();

        if ($snapshot->isNotEmpty()) {
            return $snapshot->implode(PHP_EOL.PHP_EOL);
        }

        return PaymentMethod::query()
            ->where('status', 'active')
            ->where('is_visible', true)
            ->orderBy('sort_order')
            ->get()
            ->values()
            ->map(fn (PaymentMethod $paymentMethod, int $index): string => $this->renderPaymentInstructionEntry([
                'name' => $paymentMethod->name,
                'instructions' => $paymentMethod->instructions,
                'account_holder' => $paymentMethod->account_holder,
                'account_reference' => $paymentMethod->account_reference,
                'details' => $paymentMethod->details_json,
            ], $index + 1))
            ->filter()
            ->implode(PHP_EOL.PHP_EOL);
    }

    /**
     * @param  array{name?: mixed, instructions?: mixed, account_holder?: mixed, account_reference?: mixed, details?: mixed}  $method
     */
    public function renderPaymentInstructionEntry(array $method, ?int $index = null): WhatsAppReply|string
    {
        $lines = [];
        $name = trim((string) ($method['name'] ?? ''));
        $accountHolder = trim((string) ($method['account_holder'] ?? ''));
        $accountReference = trim((string) ($method['account_reference'] ?? ''));
        $instructions = trim((string) ($method['instructions'] ?? ''));
        $details = is_array($method['details'] ?? null) ? $method['details'] : [];

        if ($index !== null) {
            $lines[] = $name !== ''
                ? $this->bold("{$index}. {$name}")
                : $this->bold("{$index}. Método de pago");
        } elseif ($name !== '') {
            $lines[] = $this->bold($name);
        }

        if ($accountHolder !== '') {
            $lines[] = "Titular: {$accountHolder}";
        }

        if ($accountReference !== '') {
            $lines[] = 'Número de cuenta: '.$this->bold($accountReference);
        }

        foreach ($details as $key => $value) {
            $normalizedValue = trim((string) $value);

            if ($normalizedValue === '') {
                continue;
            }

            $label = Str::of((string) $key)
                ->replace('_', ' ')
                ->squish()
                ->title()
                ->toString();

            // Cuentas, llaves y teléfonos a los que se paga.
            $isAccount = strlen((string) preg_replace('/\D/', '', $normalizedValue)) >= 5;
            $lines[] = $label.': '.($isAccount ? $this->bold($normalizedValue) : $normalizedValue);
        }

        if ($instructions !== '') {
            $lines[] = "Cómo pagar: {$instructions}";
        }

        return implode(PHP_EOL, $lines);
    }

    public function renderMyNumbers(Customer $customer): WhatsAppReply|string
    {
        $purchases = $customer->purchases()
            ->with(['numbers', 'raffle'])
            ->whereNotIn('status', ['expired', 'cancelled'])
            ->latest()
            ->take(5)
            ->get();

        if ($purchases->isEmpty()) {
            return WhatsAppReply::make('Aún no tienes compras registradas.', [self::BUY_BUTTON, self::MENU_BUTTON]);
        }

        $summary = $purchases
            ->map(function (Purchase $purchase): string {
                $numbers = $purchase->numbers->pluck('number')->implode(', ') ?: '-';
                $title = $purchase->raffle_title_snapshot ?: $purchase->raffle?->title ?: 'Rifa';

                return "• {$title}".PHP_EOL
                    ."  Números: {$numbers}".PHP_EOL
                    .'  Estado: '.self::purchaseStatusText($purchase->status);
            })
            ->implode(PHP_EOL.PHP_EOL);

        return WhatsAppReply::make('Estas son tus compras:'.PHP_EOL.PHP_EOL.$summary, [
            $purchases->contains('status', 'paid') ? ['id' => 'view_ticket:', 'title' => 'Ver boleto'] : self::BUY_BUTTON,
            self::MENU_BUTTON,
        ]);
    }

    public static function purchaseStatusText(?string $status): string
    {
        return match ($status) {
            'paid' => 'pago aprobado ✅',
            'payment_submitted' => 'comprobante en revisión',
            'reserved' => 'reservado, pendiente de pago',
            'rejected' => 'pago rechazado, envía un nuevo comprobante',
            'expired' => 'reserva vencida',
            'cancelled' => 'cancelada',
            default => 'en proceso',
        };
    }

    /**
     * Sin vendidos ni disponibles: el negocio no muestra cuántos números quedan.
     */
    public function renderDrawInfo(): WhatsAppReply|string
    {
        $raffles = $this->botRaffles->getActiveRaffles();

        if ($raffles->isEmpty()) {
            return $this->renderNoActiveRaffle();
        }

        $summary = $raffles
            ->map(fn (Raffle $raffle): string => 'Estado actual de '.$raffle->title.':'.PHP_EOL.PHP_EOL
                .'- '.$this->formatLotteryReference($raffle).PHP_EOL
                .'- Fecha: '.$this->formatRaffleDrawDate($raffle))
            ->implode(PHP_EOL.PHP_EOL);

        return WhatsAppReply::make($summary, [self::BUY_BUTTON, self::MENU_BUTTON]);
    }

    /**
     * WhatsApp admite un solo botón con enlace por mensaje: lleva a una página con los dos documentos.
     */
    public function renderLegal(): WhatsAppReply|string
    {
        return WhatsAppReply::link(
            'Consulta aquí los términos y condiciones y el tratamiento de tus datos.',
            self::LEGAL_BUTTON['title'],
            route('legal.index'),
        );
    }

    public function renderHelp(): WhatsAppReply|string
    {
        return WhatsAppReply::make('Elige una opción:', [
            ['id' => 'help_2', 'title' => 'Métodos de pago'],
            ['id' => 'help_3', 'title' => 'Mis compras'],
            ['id' => 'help_4', 'title' => 'Hablar con asesor'],
        ]);
    }

    public function renderUpcomingRaffle(): WhatsAppReply|string
    {
        $raffle = $this->botRaffles->getUpcomingRaffle();

        return WhatsAppReply::make(
            ($raffle !== null ? 'La próxima rifa: '.$raffle->title.'.' : 'Pronto anunciaremos la próxima rifa.').PHP_EOL
                .'Si quieres obtener un descuento del '.RaffleInterest::DISCOUNT_PERCENT.'%, toca el botón para registrarte.',
            [['id' => 'raffle_interest', 'title' => 'Registrarme'], self::MENU_BUTTON],
        );
    }

    public function renderProofReceived(): string
    {
        return 'Hemos recibido tu comprobante y tu compra está en revisión.';
    }

    public function renderReplaceHint(): string
    {
        return 'Si necesitas reemplazar el comprobante antes de la revisión, escribe REEMPLAZAR y envía el nuevo comprobante.';
    }

    public function renderInterestRegistered(Customer $customer, ?Raffle $raffle): WhatsAppReply
    {
        return WhatsAppReply::make(
            'Listo, '.$customer->name.'. Quedaste en la lista para '.($raffle?->title ?? 'la próxima rifa').'. Te avisaremos por este chat.',
            [self::BUY_BUTTON, self::MENU_BUTTON],
        );
    }

    public function formatMoneyWithoutDecimals(mixed $amount): string
    {
        if (! is_numeric($amount)) {
            return '$0';
        }

        return '$'.number_format((float) $amount, 0, ',', '.');
    }

    public function formatRaffleDrawDate(Raffle $raffle): string
    {
        $drawAt = $raffle->drawAt();

        if ($drawAt === null) {
            return 'Fecha pendiente por confirmar';
        }

        $drawAt = $drawAt->copy()->locale('es');
        $month = Str::ucfirst($drawAt->translatedFormat('F'));

        return $drawAt->translatedFormat('j').' de '.$month.' de '.$drawAt->translatedFormat('Y')
            .' a las '.$drawAt->format('g:i A');
    }

    public function formatLotteryReference(Raffle $raffle): string
    {
        $lotteryName = trim((string) ($raffle->lottery_name ?? ''));
        $lotteryText = trim((string) ($raffle->lottery_text ?? ''));
        $drawNumber = trim((string) ($raffle->lottery_draw_number ?? ''));

        if ($lotteryText !== '') {
            $segments = [];
            // Evita "Lotería de Medellín Lotería de Medellín" cuando el texto ya trae el nombre.
            $headline = $lotteryName !== '' && ! Str::contains(Str::lower($lotteryText), Str::lower($lotteryName))
                ? trim($lotteryText.' '.$lotteryName)
                : $lotteryText;

            if ($headline !== '') {
                $segments[] = $headline;
            }

            if ($drawNumber !== '') {
                $segments[] = 'sorteo #'.$drawNumber;
            }

            return implode(' ', $segments);
        }

        if ($lotteryName === '') {
            return $drawNumber !== ''
                ? 'Sorteo: #'.$drawNumber
                : 'Sorteo: Referencia pendiente';
        }

        return $drawNumber !== ''
            ? "Sorteo: {$lotteryName} #{$drawNumber}"
            : "Sorteo: {$lotteryName}";
    }

    public function renderPaymentMethods(): WhatsAppReply|string
    {
        $base = $this->resolvePublishedContentAction->byIntent(
            'payment_methods',
            [],
            'Puedes pagar usando los métodos habilitados por la empresa. Te enviaremos las instrucciones exactas dentro del flujo de compra.',
        );

        $methods = PaymentMethod::query()
            ->where('status', 'active')
            ->where('is_visible', true)
            ->orderBy('sort_order')
            ->get()
            ->map(fn (PaymentMethod $paymentMethod): string => "- {$paymentMethod->name}: {$paymentMethod->account_reference}")
            ->implode(PHP_EOL);

        return $methods !== ''
            ? $base.PHP_EOL.PHP_EOL.$methods
            : $base;
    }

    public function renderDrawDate(ConversationState $state): WhatsAppReply|string
    {
        $raffle = $state->currentRaffle;

        if ($raffle !== null) {
            return $this->resolvePublishedContentAction->byIntent(
                'draw_date',
                [
                    'raffle_title' => $raffle->title,
                    'draw_date' => $raffle->draw_date?->format('Y-m-d'),
                    'draw_time' => $raffle->draw_time,
                    'lottery_name' => $raffle->lottery_name,
                    'lottery_draw_number' => $raffle->lottery_draw_number,
                ],
                "El sorteo de {$raffle->title} se realiza el {$raffle->draw_date?->format('Y-m-d')} a las {$raffle->draw_time}.",
            );
        }

        $raffles = $this->botRaffles->getActiveRaffles();

        if ($raffles->isEmpty()) {
            return $this->renderNoActiveRaffle();
        }

        if ($raffles->count() === 1) {
            $singleRaffle = $raffles->first();

            return $this->resolvePublishedContentAction->byIntent(
                'draw_date',
                [
                    'raffle_title' => $singleRaffle->title,
                    'draw_date' => $singleRaffle->draw_date?->format('Y-m-d'),
                    'draw_time' => $singleRaffle->draw_time,
                    'lottery_name' => $singleRaffle->lottery_name,
                    'lottery_draw_number' => $singleRaffle->lottery_draw_number,
                ],
                "El sorteo de {$singleRaffle->title} se realiza el {$singleRaffle->draw_date?->format('Y-m-d')} a las {$singleRaffle->draw_time}.",
            );
        }

        $summary = $raffles
            ->map(fn (Raffle $activeRaffle): string => "- {$activeRaffle->title}: {$activeRaffle->draw_date?->format('Y-m-d')} {$activeRaffle->draw_time} | {$activeRaffle->lottery_name} #{$activeRaffle->lottery_draw_number}")
            ->implode(PHP_EOL);

        return 'Estas son las fechas de sorteo de las rifas activas:'.PHP_EOL.$summary;
    }
}
