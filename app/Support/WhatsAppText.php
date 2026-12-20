<?php

namespace App\Support;

/**
 * Muestra el formato de WhatsApp en el panel. El texto del cliente siempre se escapa primero.
 */
final class WhatsAppText
{
    public static function toHtml(?string $text): string
    {
        return (string) preg_replace('/(?<![\w*])\*(?=\S)([^*\n]+?)(?<=\S)\*(?![\w*])/u', '<strong>$1</strong>', e((string) $text));
    }
}
