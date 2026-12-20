<?php

namespace App\Filament\Resources\RaffleInterests\Pages;

use App\Filament\Resources\RaffleInterests\RaffleInterestResource;
use App\Filament\Support\CsvDownload;
use App\Models\RaffleInterest;
use Filament\Resources\Pages\ListRecords;

class ListRaffleInterests extends ListRecords
{
    protected static string $resource = RaffleInterestResource::class;

    protected ?string $subheading = 'Solo guarda los datos: el descuento todavía no se aplica a ninguna compra.';

    protected function getHeaderActions(): array
    {
        return [
            CsvDownload::action('registros-proxima-rifa', [
                'Cliente' => fn (RaffleInterest $interest) => $interest->name,
                'Teléfono' => fn (RaffleInterest $interest) => ltrim((string) $interest->phone, '+'),
                'Rifa' => fn (RaffleInterest $interest) => $interest->raffle_title,
                'Descuento ofrecido (%)' => fn (RaffleInterest $interest) => $interest->discount_percent,
                'Se registró' => fn (RaffleInterest $interest) => $interest->created_at?->format('Y-m-d H:i'),
            ]),
        ];
    }
}
