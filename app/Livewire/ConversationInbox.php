<?php

namespace App\Livewire;

use App\Actions\Conversations\HumanHandoffAction;
use App\Enums\PanelPermission;
use App\Filament\Resources\Conversations\ConversationResource;
use App\Filament\Support\PanelAccess;
use App\Models\ConversationState;
use App\Models\User;
use App\Models\WhatsappMessage;
use Filament\Notifications\Notification;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use InvalidArgumentException;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Bandeja de conversaciones al estilo WhatsApp Web: lista de chats a la
 * izquierda y el chat seleccionado a la derecha, en la misma pantalla.
 */
class ConversationInbox extends Component
{
    /** Cuántos chats se muestran en la lista (los más recientes). */
    protected const LIST_SIZE = 60;

    #[Url(as: 'c')]
    public ?int $selectedId = null;

    #[Url(as: 'q', except: '')]
    public string $search = '';

    /** all | waiting | mine | human */
    #[Url(as: 'f', except: 'all')]
    public string $filter = 'all';

    public function select(int $id): void
    {
        $this->selectedId = $id;
    }

    public function closeChat(): void
    {
        $this->selectedId = null;
    }

    public function setFilter(string $filter): void
    {
        $this->filter = in_array($filter, ['all', 'waiting', 'mine', 'human'], true) ? $filter : 'all';
    }

    public function take(HumanHandoffAction $handoff): void
    {
        $this->runHandoff(fn (ConversationState $state, User $user) => $handoff->assign($state, $user, $user));
    }

    public function release(HumanHandoffAction $handoff): void
    {
        $this->runHandoff(fn (ConversationState $state, User $user) => $handoff->release($state, $user));
    }

    /** El chat avisa cuando un agente responde (y con eso toma la conversación). */
    #[On('handoff-updated')]
    public function refreshList(): void {}

    public function canManage(): bool
    {
        return PanelAccess::allows(PanelPermission::ConversationsManage);
    }

    protected function runHandoff(callable $callback): void
    {
        $user = Auth::user();
        $state = $this->selected();

        abort_unless($user instanceof User && $state !== null && $this->canManage(), 403);

        try {
            $callback($state, $user);
        } catch (InvalidArgumentException $exception) {
            Notification::make()->title($exception->getMessage())->danger()->send();
        }
    }

    protected function selected(): ?ConversationState
    {
        if ($this->selectedId === null) {
            return null;
        }

        return ConversationState::query()
            ->whatsapp()
            ->with(['customer', 'assignedUser:id,name'])
            ->find($this->selectedId);
    }

    /**
     * @return Collection<int, ConversationState>
     */
    protected function conversations(): Collection
    {
        $userId = Auth::id();
        $search = trim($this->search);

        $states = ConversationState::query()
            ->whatsapp()
            ->with(['customer', 'assignedUser:id,name'])
            ->when($this->filter === 'waiting', fn (Builder $query) => $query->awaitingAgent())
            ->when($this->filter === 'human', fn (Builder $query) => $query->withHuman())
            ->when($this->filter === 'mine', fn (Builder $query) => $query->where('assigned_user_id', $userId))
            ->when($search !== '', function (Builder $query) use ($search): void {
                $like = '%'.mb_strtolower($search).'%';
                $digits = preg_replace('/\D+/', '', $search);

                $query->whereHas('customer', function (Builder $customer) use ($like, $digits): void {
                    $customer->whereRaw('lower(name) like ?', [$like])
                        ->orWhereRaw('lower(wa_username) like ?', [$like])
                        ->orWhereRaw('lower(document_number) like ?', [$like])
                        ->when($digits !== '', fn (Builder $q) => $q->orWhere('phone', 'like', '%'.$digits.'%'));
                });
            })
            // Más reciente arriba, como en WhatsApp.
            ->orderByRaw('greatest(coalesce(last_user_message_at, created_at), coalesce(last_bot_message_at, created_at), coalesce(last_agent_message_at, created_at)) desc')
            ->limit(self::LIST_SIZE)
            ->get();

        // Último mensaje de cada chat para la vista previa (una sola consulta).
        $lastIds = WhatsappMessage::query()
            ->whereIn('customer_id', $states->pluck('customer_id'))
            ->selectRaw('max(id) as id')
            ->groupBy('customer_id')
            ->pluck('id');

        $lastMessages = WhatsappMessage::query()->whereIn('id', $lastIds)->get()->keyBy('customer_id');

        return $states->each(fn (ConversationState $state) => $state->setRelation('previewMessage', $lastMessages->get($state->customer_id)));
    }

    public static function previewText(?WhatsappMessage $message): string
    {
        if ($message === null) {
            return '';
        }

        $text = trim((string) $message->body_text);

        $label = match ($message->message_type) {
            'image' => '📷 Foto',
            'audio' => '🎤 Audio',
            'video' => '🎥 Video',
            'document' => '📄 '.($message->payload_json['document']['filename'] ?? 'Documento'),
            'sticker' => '🏷️ Sticker',
            'location' => '📍 Ubicación',
            'contacts' => '👤 Contacto',
            'reaction' => 'Reaccionó '.($text !== '' ? $text : ''),
            default => null,
        };

        if ($label !== null && in_array($message->message_type, ['image', 'video', 'document'], true) && $text !== '') {
            return $label.' · '.$text;
        }

        return $label ?? str_replace(["\r", "\n"], ' ', $text);
    }

    public function render(): View
    {
        return view('livewire.conversation-inbox', [
            'conversations' => $this->conversations(),
            'selected' => $this->selected(),
            'waitingCount' => ConversationState::query()->whatsapp()->awaitingAgent()->count(),
            'canManage' => $this->canManage(),
            'detailUrl' => fn (ConversationState $state): string => ConversationResource::getUrl('view', ['record' => $state]),
        ]);
    }
}
