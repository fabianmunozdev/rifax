<?php

namespace App\Filament\Resources\PurchaseAttempts\Pages;

use App\Filament\Resources\PurchaseAttempts\PurchaseAttemptResource;
use App\Filament\Support\CsvDownload;
use App\Models\PurchaseAttempt;
use Filament\Resources\Pages\ListRecords;

class ListPurchaseAttempts extends ListRecords
{
    protected static string $resource = PurchaseAttemptResource::class;

    protected ?string $subheading = 'Clientes que empezaron a comprar y no terminaron, con el paso en que se quedaron.';

    protected function getHeaderActions(): array
    {
        return [
            CsvDownload::action('compras-abandonadas', [
                'Cliente' => fn (PurchaseAttempt $attempt) => $attempt->customer?->name,
                'Teléfono' => fn (PurchaseAttempt $attempt) => ltrim((string) $attempt->customer?->phone, '+'),
                'Se quedó en' => fn (PurchaseAttempt $attempt) => PurchaseAttempt::STEPS[$attempt->last_step] ?? $attempt->last_step,
                'Rifa' => fn (PurchaseAttempt $attempt) => $attempt->raffle_title,
                'Números' => fn (PurchaseAttempt $attempt) => $attempt->quantity,
                'Empezó' => fn (PurchaseAttempt $attempt) => $attempt->created_at?->format('Y-m-d H:i'),
                'Último movimiento' => fn (PurchaseAttempt $attempt) => $attempt->last_activity_at?->format('Y-m-d H:i'),
                'Compró después' => fn (PurchaseAttempt $attempt) => $attempt->bought_later ? 'Sí' : 'No',
            ]),
        ];
    }
}
