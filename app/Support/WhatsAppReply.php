<?php

namespace App\Support;

use InvalidArgumentException;

final class WhatsAppReply implements \Stringable
{
    public readonly string $body;

    /** @var list<array{id: string, title: string}> */
    public readonly array $buttons;

    /**
     * Botón que abre una página. WhatsApp admite uno solo por mensaje y sin botones de respuesta.
     *
     * @var array{title: string, url: string}|null
     */
    public readonly ?array $link;

    /**
     * @param  string  $body
     * @param  list<array{id?: string, title?: string, 0?: string, 1?: string}|string>  $buttons
     * @param  self|null  $followUp  segundo mensaje, que se envía justo después de este
     */
    public function __construct(string $body, array $buttons = [], ?array $link = null, public readonly ?self $followUp = null)
    {
        $body = trim($body);
        if ($body === '') {
            throw new InvalidArgumentException('WhatsAppReply body cannot be empty.');
        }

        $cleanButtons = [];
        foreach ($buttons as $idx => $button) {
            if (is_string($button)) {
                $title = trim($button);
                $id = 'btn_'.($idx + 1).'_'.mb_strtolower((string) preg_replace('/[^A-Z0-9Ñ]+/u', '_', $this->normalize($title)));
            } else {
                $title = trim((string) ($button['title'] ?? $button[1] ?? ''));
                $id = trim((string) ($button['id'] ?? $button[0] ?? ''));
                if ($id === '') {
                    $id = 'btn_'.($idx + 1).'_'.mb_strtolower((string) preg_replace('/[^A-Z0-9Ñ]+/u', '_', $this->normalize($title)));
                }
            }

            if ($title === '') {
                continue;
            }

            if (mb_strlen($title) > 20) {
                $title = mb_substr($title, 0, 19).'…';
            }

            if (mb_strlen($id) > 256) {
                $id = substr($id, 0, 250).'_'.dechex(crc32($id));
            }

            $cleanButtons[] = ['id' => $id, 'title' => $title];
        }

        if (count($cleanButtons) > 3) {
            $cleanButtons = array_slice($cleanButtons, 0, 3);
        }

        $this->body = $body;
        $this->buttons = $link !== null ? [] : $cleanButtons;
        $this->link = $link !== null ? ['title' => mb_substr(trim($link['title']), 0, 20), 'url' => $link['url']] : null;
    }

    /**
     * Antepone texto conservando los botones.
     */
    public static function prefixed(string $prefix, self|string $reply): self|string
    {
        if ($reply instanceof self) {
            return new self($prefix.$reply->body, $reply->buttons, $reply->link, $reply->followUp);
        }

        return $prefix.$reply;
    }

    /**
     * Permite concatenar la respuesta como texto (los botones se pierden).
     */
    public function __toString(): string
    {
        return $this->body;
    }

    public function hasButtons(): bool
    {
        return $this->buttons !== [];
    }

    public function isInteractive(): bool
    {
        // Meta rechaza un mensaje con botones de más de 1024 caracteres: en ese caso sale como texto.
        return ($this->buttons !== [] || $this->link !== null) && mb_strlen($this->body) <= 1024;
    }

    /**
     * Texto que se envía: si el botón con enlace no cabe, la dirección va escrita.
     */
    public function messageBody(): string
    {
        return $this->link !== null && ! $this->isInteractive() ? $this->body.PHP_EOL.$this->link['url'] : $this->body;
    }

    public static function link(string $body, string $title, string $url, ?self $followUp = null): self
    {
        return new self($body, [], ['title' => $title, 'url' => $url], $followUp);
    }

    /**
     * Contenido para guardar en whatsapp_messages.payload_json.
     *
     * @return array<string, mixed>
     */
    public function toMessagePayload(): array
    {
        return $this->isInteractive()
            ? [
                'interactive' => $this->toInteractiveMetaPayload(),
                'interactive_buttons' => $this->link !== null ? [$this->link] : $this->buttons,
            ]
            : ['text' => ['body' => $this->messageBody()]];
    }

    /**
     * @return array<string, mixed>
     */
    public function toInteractiveMetaPayload(): array
    {
        if ($this->link !== null) {
            return [
                'type' => 'cta_url',
                'body' => ['text' => $this->body],
                'action' => [
                    'name' => 'cta_url',
                    'parameters' => ['display_text' => $this->link['title'], 'url' => $this->link['url']],
                ],
            ];
        }

        $buttons = [];
        foreach ($this->buttons as $button) {
            $buttons[] = [
                'type' => 'reply',
                'reply' => [
                    'id' => $button['id'],
                    'title' => $button['title'],
                ],
            ];
        }

        return [
            'type' => 'button',
            'body' => [
                'text' => $this->body,
            ],
            'action' => [
                'buttons' => $buttons,
            ],
        ];
    }

    /**
     * @param  list<array{id: string, title: string}>  $buttons
     */
    public static function make(string $body, array $buttons = []): self
    {
        return new self($body, $buttons);
    }

    private function normalize(string $text): string
    {
        $normalized = mb_strtoupper($text);
        if (function_exists('normalizer_normalize')) {
            $decomposed = normalizer_normalize($normalized, \Normalizer::FORM_D);
            if ($decomposed !== false) {
                $normalized = (string) preg_replace('/\p{Mn}/u', '', $decomposed);
            }
        }

        return trim($normalized);
    }
}
