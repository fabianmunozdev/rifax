<?php

namespace App\Http\Controllers;

use App\Enums\PanelPermission;
use App\Filament\Support\PanelAccess;
use App\Models\BotFlowBoard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;

/**
 * Página para que el cliente vea los flujos del bot como chats y proponga cambios.
 * Se entra con un enlace firmado que vence; nada de lo que se guarda aquí cambia el bot.
 */
class BotFlowController extends Controller
{
    public function show(Request $request): Response
    {
        $draft = BotFlowBoard::draft();
        $expires = now()->setTimestamp((int) $request->query('expires'));

        return $this->page($draft, [
            'save' => URL::temporarySignedRoute('bot-flows.save', $expires),
            'submit' => URL::temporarySignedRoute('bot-flows.submit', $expires),
            'reset' => URL::temporarySignedRoute('bot-flows.reset', $expires),
        ]);
    }

    public function review(BotFlowBoard $board): Response
    {
        abort_unless(PanelAccess::allows(PanelPermission::ContentEntriesManage), 403);

        return $this->page($board, null);
    }

    public function save(Request $request): JsonResponse
    {
        $data = $this->validated($request);

        return DB::transaction(function () use ($data): JsonResponse {
            $draft = BotFlowBoard::query()->where('status', BotFlowBoard::DRAFT)->latest('id')->lockForUpdate()->firstOrFail();

            // Si otra persona guardó antes, no se pisa su trabajo.
            if ($draft->version !== $data['version']) {
                return response()->json(['message' => 'Otra persona guardó cambios en esta página.'], 409);
            }

            $draft->forceFill(['board_json' => $data['flows'], 'version' => $draft->version + 1])->save();

            return response()->json(['version' => $draft->version]);
        });
    }

    public function submit(Request $request): JsonResponse
    {
        $data = $request->validate([
            'version' => ['required', 'integer'],
            'author' => ['required', 'string', 'max:120'],
            'note' => ['nullable', 'string', 'max:4000'],
        ]);

        return DB::transaction(function () use ($data): JsonResponse {
            $draft = BotFlowBoard::query()->where('status', BotFlowBoard::DRAFT)->latest('id')->lockForUpdate()->firstOrFail();

            if ($draft->version !== (int) $data['version']) {
                return response()->json(['message' => 'Otra persona guardó cambios en esta página.'], 409);
            }

            BotFlowBoard::query()->create([
                'status' => BotFlowBoard::SUBMITTED,
                'version' => $draft->version,
                'author_name' => $data['author'],
                'note' => $data['note'] ?? null,
                'base_json' => $draft->base_json,
                'board_json' => $draft->board_json,
                'submitted_at' => now(),
            ]);

            return response()->json(['ok' => true]);
        });
    }

    /** Descarta el borrador y vuelve a los textos actuales del bot. Las propuestas enviadas se conservan. */
    public function reset(Request $request): JsonResponse
    {
        $data = $request->validate(['version' => ['required', 'integer']]);

        return DB::transaction(function () use ($data): JsonResponse {
            $draft = BotFlowBoard::query()->where('status', BotFlowBoard::DRAFT)->latest('id')->lockForUpdate()->firstOrFail();

            if ($draft->version !== (int) $data['version']) {
                return response()->json(['message' => 'Otra persona guardó cambios en esta página.'], 409);
            }

            $draft->delete();
            BotFlowBoard::draft();

            return response()->json(['ok' => true]);
        });
    }

    /**
     * @param  array<string, string>|null  $urls  null: solo lectura
     */
    protected function page(BotFlowBoard $board, ?array $urls): Response
    {
        return response()
            ->view('bot-flows.show', [
                'board' => $board,
                'payload' => [
                    'version' => $board->version,
                    'base' => $board->base_json,
                    'flows' => $board->board_json,
                    'urls' => $urls,
                ],
            ])
            ->header('X-Robots-Tag', 'noindex, nofollow')
            ->header('Referrer-Policy', 'no-referrer')
            ->header('Cache-Control', 'no-store, private');
    }

    /**
     * @return array{version: int, flows: list<array<string, mixed>>}
     */
    protected function validated(Request $request): array
    {
        abort_if(strlen($request->getContent()) > 1_000_000, 413);

        $id = ['required', 'string', 'max:80', 'regex:/^[A-Za-z0-9_-]+$/'];
        $target = ['nullable', 'string', 'max:80', 'regex:/^[A-Za-z0-9_-]+$/'];

        $data = $request->validate([
            'version' => ['required', 'integer'],
            'flows' => ['required', 'array', 'list', 'min:1', 'max:80'],
            'flows.*.id' => [...$id, 'distinct'],
            'flows.*.title' => ['nullable', 'string', 'max:120'],
            'flows.*.summary' => ['nullable', 'string', 'max:300'],
            'flows.*.steps' => ['present', 'array', 'list', 'max:150'],
            'flows.*.steps.*.id' => [...$id, 'distinct'],
            'flows.*.steps.*.from' => ['required', 'in:bot,client,note'],
            'flows.*.steps.*.text' => ['nullable', 'string', 'max:4096'],
            'flows.*.steps.*.media' => ['nullable', 'in:image,audio,document'],
            'flows.*.steps.*.buttons' => ['present', 'array', 'list', 'max:3'],
            'flows.*.steps.*.buttons.*.title' => ['nullable', 'string', 'max:40'],
            'flows.*.steps.*.buttons.*.to' => $target,
            'flows.*.steps.*.paths' => ['present', 'array', 'list', 'max:12'],
            'flows.*.steps.*.paths.*.when' => ['nullable', 'string', 'max:120'],
            'flows.*.steps.*.paths.*.to' => $target,
            'flows.*.steps.*.comments' => ['present', 'array', 'list', 'max:50'],
            'flows.*.steps.*.comments.*.text' => ['required', 'string', 'max:2000'],
            'flows.*.steps.*.comments.*.by' => ['nullable', 'string', 'max:120'],
            'flows.*.steps.*.comments.*.at' => ['nullable', 'string', 'max:40'],
        ]);

        return ['version' => (int) $data['version'], 'flows' => $data['flows']];
    }
}
