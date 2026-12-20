<?php

namespace App\Filament\Resources\PurchaseAttempts;

use App\Enums\PanelPermission;
use App\Filament\Resources\BaseResource;
use App\Filament\Resources\Customers\CustomerResource;
use App\Filament\Resources\PurchaseAttempts\Pages\ListPurchaseAttempts;
use App\Filament\Support\AdminNavigationGroup;
use App\Filament\Support\PanelAccess;
use App\Models\PurchaseAttempt;
use BackedEnum;
use Filament\Forms\Components\DatePicker;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

/**
 * Consulta: quién empezó a comprar, no terminó, y en qué paso se quedó.
 */
class PurchaseAttemptResource extends BaseResource
{
    protected static string|UnitEnum|null $navigationGroup = AdminNavigationGroup::Reports;

    protected static ?int $navigationSort = 1;

    protected static ?string $model = PurchaseAttempt::class;

    protected static ?string $slug = 'compras-abandonadas';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowRightStartOnRectangle;

    protected static ?string $navigationLabel = 'Compras abandonadas';

    protected static ?string $modelLabel = 'compra abandonada';

    protected static ?string $pluralModelLabel = 'compras abandonadas';

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->abandoned()->withBoughtLater()->with('customer');
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('customer.name')
                    ->label('Cliente')
                    ->placeholder('Sin nombre')
                    ->searchable(),
                TextColumn::make('customer.phone')
                    ->label('Teléfono')
                    ->placeholder('-')
                    ->copyable()
                    ->searchable(),
                TextColumn::make('last_step')
                    ->label('Se quedó en')
                    ->badge()
                    ->color(fn (string $state): string => in_array($state, ['payment', 'rejected'], true) ? 'warning' : 'gray')
                    ->formatStateUsing(fn (string $state): string => PurchaseAttempt::STEPS[$state] ?? $state),
                TextColumn::make('raffle_title')
                    ->label('Rifa')
                    ->placeholder('No la eligió')
                    ->searchable(),
                TextColumn::make('quantity')
                    ->label('Números')
                    ->placeholder('-')
                    ->numeric(),
                TextColumn::make('last_activity_at')
                    ->label('Último movimiento')
                    ->dateTime('j M Y, g:i a')
                    ->sortable(),
                IconColumn::make('bought_later')
                    ->label('Compró después')
                    ->boolean()
                    ->falseColor('gray'),
            ])
            ->defaultSort('last_activity_at', 'desc')
            ->recordUrl(fn (PurchaseAttempt $record): ?string => $record->customer !== null
                ? CustomerResource::getUrl('view', ['record' => $record->customer])
                : null)
            ->filters([
                SelectFilter::make('last_step')
                    ->label('Paso')
                    ->options(PurchaseAttempt::STEPS),
                SelectFilter::make('raffle_id')
                    ->label('Rifa')
                    ->relationship('raffle', 'title'),
                TernaryFilter::make('bought_later')
                    ->label('Compró después')
                    ->queries(
                        true: fn (Builder $query): Builder => $query->whereHas('customer', PurchaseAttempt::boughtLater(...)),
                        false: fn (Builder $query): Builder => $query->whereDoesntHave('customer', PurchaseAttempt::boughtLater(...)),
                        blank: fn (Builder $query): Builder => $query,
                    ),
                Filter::make('dates')
                    ->schema([
                        DatePicker::make('from')->label('Desde'),
                        DatePicker::make('until')->label('Hasta'),
                    ])
                    ->query(fn (Builder $query, array $data): Builder => $query
                        ->when($data['from'] ?? null, fn (Builder $query, string $date): Builder => $query->whereDate('last_activity_at', '>=', $date))
                        ->when($data['until'] ?? null, fn (Builder $query, string $date): Builder => $query->whereDate('last_activity_at', '<=', $date))),
            ])
            ->emptyStateHeading('Nadie ha dejado una compra a medias')
            ->emptyStateDescription('Aquí aparecen los clientes que empiezan a comprar y pasan una hora sin avanzar, o dejan vencer su reserva.');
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
        return ['index' => ListPurchaseAttempts::route('/')];
    }
}
