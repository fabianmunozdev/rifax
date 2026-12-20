<?php

namespace Tests\Feature\WhatsApp;

use App\Filament\Pages\BotFlows;
use App\Models\BotFlowBoard;
use App\Models\User;
use App\Support\BotFlow\BotFlowCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Tests\TestCase;

class BotFlowBoardTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Los textos copiados en el catálogo deben existir en el código del bot: si alguien
     * cambia uno y no el otro, el cliente estaría revisando un texto viejo.
     */
    public function test_catalog_texts_match_the_real_bot(): void
    {
        $source = collect([app_path('Actions'), app_path('Support/PickerPurchaseOrchestrator.php'), database_path('seeders')])
            ->flatMap(fn (string $path) => is_dir($path) ? File::allFiles($path) : [$path])
            ->map(fn ($file): string => File::get((string) $file))
            ->implode("\n");
        $source = preg_replace("/\{\\\$variables\['(\w+)'\]\}/", '{$1}', $source);

        $code = File::get(app_path('Support/BotFlow/BotFlowCatalog.php'));
        // Solo las frases que el catálogo escribe en mensajes del bot o como textos de respaldo.
        preg_match_all('/(?:\$this->bot\(|self::HANDOFF|private const HANDOFF = |\[\], |make\(\s*\$this->template\(\'\w+\', |\$this->template\(\'\w+\', )(["\'])((?:(?!\1).)+)\1/u', $code, $matches);

        $checked = 0;
        foreach ($matches[2] as $text) {
            foreach (preg_split('/\\\\n|(?<=[.}]) /', $text) as $line) {
                $line = trim($line);
                if (mb_strlen($line) < 25 || Str::contains($line, ['Ana Pérez', 'Casco KYT'])) {
                    continue;
                }
                $this->assertStringContainsString($line, $source, 'El bot ya no usa este texto: '.$line);
                $checked++;
            }
        }

        $this->assertGreaterThan(15, $checked);
    }

    public function test_every_path_leads_to_an_existing_flow(): void
    {
        $flows = collect(app(BotFlowCatalog::class)->flows());
        $ids = $flows->pluck('id');

        $flows->flatMap(fn (array $flow): array => $flow['steps'])
            ->flatMap(fn (array $step): array => [...$step['buttons'], ...$step['paths']])
            ->pluck('to')->filter()
            ->each(fn (string $target) => $this->assertContains($target, $ids));

        $stepIds = $flows->flatMap(fn (array $flow): array => array_column($flow['steps'], 'id'));
        $this->assertSame($stepIds->count(), $stepIds->unique()->count());
    }

    public function test_the_page_needs_a_valid_link(): void
    {
        $this->get('/flujos-del-bot')->assertForbidden();
        $this->postJson('/flujos-del-bot/guardar', [])->assertForbidden();

        $url = BotFlowBoard::shareUrl();
        $this->get($url)->assertOk()->assertSee('Flujos del bot')->assertHeader('X-Robots-Tag', 'noindex, nofollow');

        $this->travel(BotFlowBoard::LINK_DAYS + 1)->days();
        $this->get($url)->assertForbidden();
    }

    public function test_changes_are_saved_and_never_overwrite_someone_elses(): void
    {
        $draft = BotFlowBoard::draft();
        $flows = $draft->board_json;
        $flows[0]['steps'][1]['text'] = 'Hola, bienvenido a Mega Elite';
        $flows[0]['steps'][1]['comments'][] = ['text' => 'Más corto', 'by' => 'Dueño', 'at' => '2026-12-17T10:00:00Z'];

        $this->postJson($this->signed('save'), ['version' => 1, 'flows' => $flows])->assertOk()->assertJson(['version' => 2]);
        $this->assertSame('Hola, bienvenido a Mega Elite', $draft->fresh()->board_json[0]['steps'][1]['text']);

        $flows[0]['title'] = 'Pisado';
        $this->postJson($this->signed('save'), ['version' => 1, 'flows' => $flows])->assertConflict();
        $this->assertSame('Saludo y menú', $draft->fresh()->board_json[0]['title']);
    }

    public function test_malformed_boards_are_rejected(): void
    {
        $flows = BotFlowBoard::draft()->board_json;
        $flows[0]['steps'][0]['from'] = 'hacker';

        $this->postJson($this->signed('save'), ['version' => 1, 'flows' => $flows])->assertUnprocessable();
    }

    public function test_a_submitted_proposal_is_a_frozen_copy_the_team_can_review(): void
    {
        $flows = BotFlowBoard::draft()->board_json;
        $flows[0]['title'] = '</script><script>alert(1)</script>';
        $this->postJson($this->signed('save'), ['version' => 1, 'flows' => $flows])->assertOk();
        $this->postJson($this->signed('submit'), ['version' => 2, 'author' => 'Dueño', 'note' => 'Menos pasos'])->assertOk();
        $this->postJson($this->signed('reset'), ['version' => 2])->assertOk();

        $proposal = BotFlowBoard::query()->where('status', BotFlowBoard::SUBMITTED)->sole();
        $this->assertSame($flows[0]['title'], $proposal->board_json[0]['title']);
        $this->assertSame('Saludo y menú', BotFlowBoard::draft()->board_json[0]['title']);

        $this->get(route('bot-flows.review', $proposal))->assertForbidden();

        $this->actingAs(User::factory()->admin()->create());
        $this->get(BotFlows::getUrl())->assertOk()->assertSee('Menos pasos');
        $this->get(route('bot-flows.review', $proposal))
            ->assertOk()
            ->assertSee('Menos pasos')
            ->assertDontSee('<script>alert(1)', false);
    }

    protected function signed(string $name): string
    {
        return URL::temporarySignedRoute('bot-flows.'.$name, now()->addDay());
    }
}
