<?php

namespace App\Filament\Pages;

use App\Enums\PanelPermission;
use App\Filament\Support\AdminNavigationGroup;
use App\Filament\Support\PanelAccess;
use App\Models\BotFlowBoard;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Collection;
use UnitEnum;

/**
 * Enlace para compartir los flujos del bot con el cliente y las propuestas que envía.
 */
class BotFlows extends Page
{
    protected static string|UnitEnum|null $navigationGroup = AdminNavigationGroup::WhatsApp;

    protected static ?int $navigationSort = 3;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChatBubbleLeftRight;

    protected static ?string $slug = 'flujos-del-bot';

    protected string $view = 'filament.admin.bot-flows.index';

    public static function canAccess(): bool
    {
        return PanelAccess::allows(PanelPermission::ContentEntriesManage);
    }

    public static function getNavigationLabel(): string
    {
        return 'Flujos del bot';
    }

    public function getTitle(): string
    {
        return 'Flujos del bot';
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('open_editor')
                ->label('Abrir flujos')
                ->icon(Heroicon::OutlinedArrowTopRightOnSquare)
                ->color('primary')
                ->url(fn (): string => BotFlowBoard::shareUrl(), shouldOpenInNewTab: true),
        ];
    }

    /**
     * @return array{shareUrl: string, linkDays: int, proposals: Collection<int, BotFlowBoard>}
     */
    protected function getViewData(): array
    {
        return [
            'shareUrl' => BotFlowBoard::shareUrl(),
            'linkDays' => BotFlowBoard::LINK_DAYS,
            'proposals' => BotFlowBoard::query()
                ->where('status', BotFlowBoard::SUBMITTED)
                ->latest('id')
                ->limit(50)
                ->get(['id', 'author_name', 'note', 'submitted_at']),
        ];
    }
}
