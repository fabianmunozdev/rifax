<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * La boleta ya no lleva código QR. Solo cambia las frases originales de los
 * términos; lo que el equipo haya reescrito queda igual.
 */
return new class extends Migration
{
    private const PHRASES = [
        'con un código y un código QR que cualquiera' => 'con un código que cualquiera',
        'tiene un código único y un código QR. Puedes' => 'tiene un código único. Puedes',
    ];

    public function up(): void
    {
        $this->swap(self::PHRASES);
    }

    public function down(): void
    {
        $this->swap(array_flip(self::PHRASES));
    }

    /**
     * @param  array<string, string>  $phrases
     */
    private function swap(array $phrases): void
    {
        $page = DB::table('legal_pages')->where('slug', 'terminos-y-condiciones')->first();

        if ($page === null) {
            return;
        }

        $body = strtr((string) $page->body, $phrases);

        if ($body !== $page->body) {
            DB::table('legal_pages')->where('id', $page->id)->update(['body' => $body, 'updated_at' => now()]);
        }
    }
};
