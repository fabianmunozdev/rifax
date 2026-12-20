<?php

namespace App\Filament\Resources\RaffleInterests;

use App\Enums\PanelPermission;
use App\Filament\Resources\BaseResource;
use App\Filament\Resources\Customers\CustomerResource;
use App\Filament\Resources\RaffleInterests\Pages\ListRaffleInterests;
use App\Filament\Support\AdminNavigationGroup;
use App\Filament\Support\PanelAccess;
use App\Models\RaffleInterest;
use BackedEnum;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use UnitEnum;

/**
 * Consulta: quién se registró por el bot para el descuento de la próxima rifa.
 */
class RaffleInterestResource extends BaseResource
{
    protected static string|UnitEnum|null $navigationGroup = AdminNavigationGroup::Reports;

    protected static ?int $navigationSort = 2;

    protected static ?string $model = RaffleInterest::class;

    protected static ?string $slug = 'registros-proxima-rifa';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUserPlus;

    protected static ?string $navigationLabel = 'Registros próxima rifa';

    protected static ?string $modelLabel = 'registro';

    protected static ?string $pluralModelLabel = 'registros para la próxima rifa';

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')->label('Cliente')->placeholder('Sin nombre')->searchable(),
                TextColumn::make('phone')->label('Teléfono')->placeholder('-')->copyable()->searchable(),
                TextColumn::make('raffle_title')->label('Rifa')->placeholder('Próxima rifa, sin crear')->searchable(),
                TextColumn::make('discount_percent')->label('Descuento ofrecido')->suffix(' %'),
                TextColumn::make('created_at')->label('Se registró')->dateTime('j M Y, g:i a')->sortable(),
            ])
            ->defaultSort('created_at', 'desc')
            ->recordUrl(fn (RaffleInterest $record): string => CustomerResource::getUrl('view', ['record' => $record->customer_id]))
            ->filters([
                SelectFilter::make('raffle_id')->label('Rifa')->relationship('raffle', 'title'),
            ])
            ->emptyStateHeading('Todavía no hay registros')
            ->emptyStateDescription('Aparecen cuando un cliente toca "Registrarme" en la opción Próxima rifa del bot.');
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canViewAny(): bool
    {
        return PanelAccess::allows(PanelPermission::CustomersView);
    }

    public static function getPages(): array
    {
        return ['index' => ListRaffleInterests::route('/')];
    }
}
