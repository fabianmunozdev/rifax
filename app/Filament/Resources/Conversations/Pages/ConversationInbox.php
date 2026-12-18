<?php

namespace App\Filament\Resources\Conversations\Pages;

use App\Filament\Resources\Conversations\ConversationResource;
use Filament\Actions\Action;
use Filament\Resources\Pages\Page;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;

/**
 * Página principal de Conversaciones: bandeja al estilo WhatsApp Web.
 * La tabla con filtros avanzados sigue disponible en "Vista de tabla".
 */
class ConversationInbox extends Page
{
    protected static string $resource = ConversationResource::class;

    protected string $view = 'filament.admin.conversations.inbox';

    protected Width|string|null $maxContentWidth = Width::Full;

    public function getTitle(): string
    {
        return __('admin.resources.conversations.navigation');
    }

    public function getBreadcrumbs(): array
    {
        return [];
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('table_view')
                ->label('Vista de tabla')
                ->icon(Heroicon::OutlinedTableCells)
                ->color('gray')
                ->url(ConversationResource::getUrl('list')),
        ];
    }
}
