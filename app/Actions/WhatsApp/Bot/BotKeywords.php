<?php

namespace App\Actions\WhatsApp\Bot;

use Illuminate\Support\Str;

/**
 * Detección de comandos y palabras clave del cliente (MENU, ASESOR, CANCELAR...).
 */
class BotKeywords
{
    public const LEGAL_KEYWORDS = ['CONDICIONES', 'POLITICA', 'PRIVACIDAD', 'TERMINOS', 'TRATAMIENTO DE DATOS'];

    public const UPCOMING_KEYWORDS = ['PROXIMA RIFA', 'PROXIMAS RIFAS'];

    public function expandButtonPayloadToText(string $payload): string
    {
        $payload = trim($payload);

        if ($payload === '') {
            return '';
        }

        // Cada botón se traduce a una frase propia: un número suelto significaría otra cosa en otro paso
        // si el cliente toca un botón de un mensaje anterior.
        $alias = [
            'main_menu' => 'MENU',
            'start_purchase' => 'COMPRAR',
            'legal_info' => 'TERMINOS Y DATOS',
            'raffle_interest' => 'REGISTRARME',
            'cancel_purchase' => 'CANCELAR',
            'buy_now' => 'COMPRAR',
            'menu_1' => 'COMPRAR',
            'menu_2' => '2',
            'menu_3' => 'MIS COMPRAS',
            'menu_4' => '4',
            'menu_5' => 'PROXIMA RIFA',
            'menu_6' => '6',
            'menu_7' => 'AYUDA',
            'help_1' => 'TERMINOS Y DATOS',
            'help_2' => 'METODOS DE PAGO',
            'help_3' => 'MIS COMPRAS',
            'help_4' => 'HABLAR CON ASESOR',
            'replace_proof' => 'REEMPLAZAR',
            'expired_new_purchase' => 'COMPRAR',
            'expired_menu' => 'MENU',
            'raffle_continue' => 'COMPRAR',
            'raffle_back' => 'MENU',
            'payment_menu' => 'MENU',
            'payment_help' => 'AYUDA',
            'under_review_replace' => 'REEMPLAZAR',
            'under_review_menu' => 'MENU',
            'privacy_accept' => 'ACEPTO',
            'privacy_reject' => 'NO ACEPTO',
            'mode_manual' => 'ELEGIR YO',
            'mode_random' => 'ALEATORIO',
        ];

        if (isset($alias[$payload])) {
            return $alias[$payload];
        }

        if (Str::startsWith($payload, 'paid_menu')) {
            return 'MENU';
        }

        if (Str::startsWith($payload, 'menu_')) {
            $digit = substr($payload, 5);
            if (ctype_digit($digit)) {
                return $digit;
            }
        }

        if (preg_match('/^qty_(\d+)$/', $payload, $matches) === 1) {
            return 'CANTIDAD '.$matches[1];
        }

        if (Str::startsWith($payload, 'raffle_')) {
            $rest = substr($payload, 7);
            if (ctype_digit($rest)) {
                return 'RIFA '.$rest;
            }
        }

        if (Str::startsWith($payload, 'view_ticket:')) {
            // Los botones enviados antes no traían el número del boleto ("view_ticket:paid").
            $ticketId = substr($payload, 12);

            return trim('VER BOLETO '.(ctype_digit($ticketId) ? $ticketId : ''));
        }

        if (Str::startsWith($payload, 'ticket_web:')) {
            return '3';
        }

        return $payload;
    }

    public function extractPickerIntentToken(string $text): ?string
    {
        if (! preg_match('/(?:^|[\s:>-])PICKER\s+([A-Z0-9]+)(?:$|\b)/', $text, $matches)) {
            return null;
        }

        return $matches[1] ?? null;
    }

    public function normalizeKeywordText(string $text): string
    {
        $normalized = Str::upper(trim($text));

        if (function_exists('normalizer_normalize')) {
            $decomposed = normalizer_normalize($normalized, \Normalizer::FORM_D);
            if ($decomposed !== false) {
                $normalized = (string) preg_replace('/\p{Mn}/u', '', $decomposed);
            }
        }

        $withoutPunct = (string) preg_replace('/[^A-Z0-9Ñ\s]+/u', ' ', $normalized);
        $withoutPunct = (string) preg_replace('/\s+/u', ' ', $withoutPunct);

        return trim($withoutPunct);
    }

    /**
     * @param  list<string>  $keywords
     */
    public function containsAnyKeyword(string $normText, array $keywords): bool
    {
        if ($normText === '') {
            return false;
        }

        foreach ($keywords as $keyword) {
            if ($keyword === '') {
                continue;
            }

            if (str_contains($normText, $keyword)) {
                return true;
            }
        }

        return false;
    }

    public function isMenuCommand(string $normText): bool
    {
        return $normText === 'MENU'
            || $this->containsAnyKeyword($normText, ['MENU', 'VOLVER AL MENU', 'INICIO', 'REGRESAR AL INICIO']);
    }

    public function isHumanAgentRequest(string $normText): bool
    {
        return $this->containsAnyKeyword($normText, [
            'ASESOR', 'AGENTE', 'HUMANO', 'PERSONA REAL', 'HABLAR CON ALGUIEN',
            'HABLAR CON UNA PERSONA', 'HABLAR CON SOPORTE', 'OPERADOR',
        ]);
    }

    public function isCancelCommand(string $normText): bool
    {
        return $normText === 'CANCELAR'
            || $this->containsAnyKeyword($normText, [
                'CANCELAR', 'CANCELA', 'CANCELO', 'ANULAR', 'ANULA', 'ANULO',
                'CANCELAR COMPRA', 'ANULAR COMPRA', 'CANCELAR RESERVA', 'LIBERAR NUMEROS',
            ]);
    }

    public function isReplaceCommand(string $normText): bool
    {
        return $normText === 'REEMPLAZAR'
            || $this->containsAnyKeyword($normText, [
                'REEMPLAZAR', 'REEMPLAZA', 'REEMPLAZO', 'CAMBIAR COMPROBANTE', 'CAMBIO COMPROBANTE',
                'NUEVO COMPROBANTE', 'OTRO COMPROBANTE', 'CORREGIR COMPROBANTE',
            ]);
    }

    public function isTicketRequest(string $normText): bool
    {
        return preg_match('/^(?:VER|MI|MIS|QUIERO VER|ENVIAR|ENVIAME)(?: EL| LOS| MI| MIS)? BOLETOS?(?: \d{1,18})?$/', $normText) === 1;
    }

    public function extractTicketId(string $normText): ?int
    {
        return preg_match('/ BOLETO (\d{1,18})$/', $normText, $matches) === 1 ? (int) $matches[1] : null;
    }

    public function isInterestRequest(string $normText): bool
    {
        return in_array($normText, ['REGISTRARME', 'REGISTRO', 'QUIERO REGISTRARME'], true);
    }

    public function isFaqShortcut(string $normText): bool
    {
        if ($normText === '') {
            return false;
        }

        return $this->containsAnyKeyword($normText, ['AYUDA', ...self::LEGAL_KEYWORDS, ...self::UPCOMING_KEYWORDS, 'MIS COMPRAS', 'PAGOS', 'METODOS DE PAGO', 'SORTEO']);
    }

    public function isGreeting(string $normText): bool
    {
        if ($normText === '') {
            return false;
        }

        return $this->containsAnyKeyword($normText, [
            'HOLA', 'BUENAS', 'BUEN DIA', 'BUENOS DIAS', 'BUENAS TARDES', 'BUENAS NOCHES', 'HELLO', 'QUE TAL',
        ]);
    }

    public function isRepurchaseShortcut(string $normText): bool
    {
        if ($normText === '') {
            return false;
        }

        if ($normText === '1') {
            return true;
        }

        return $this->containsAnyKeyword($normText, [
            'COMPRAR', 'QUIERO COMPRAR', 'COMPRAR DE NUEVO', 'VOLVER A COMPRAR',
            'NUEVA COMPRA', 'OTRA VEZ', 'OTRA COMPRA', 'PARTICIPAR DE NUEVO', 'QUIERO OTRO',
        ]);
    }
}
