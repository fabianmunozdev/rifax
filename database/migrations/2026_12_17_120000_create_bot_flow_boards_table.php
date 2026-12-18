<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Flujos del bot para revisar con el cliente: un borrador compartido y las
     * propuestas enviadas (copias que ya no cambian). No afecta al bot.
     */
    public function up(): void
    {
        Schema::create('bot_flow_boards', function (Blueprint $table): void {
            $table->id();
            $table->string('status', 20)->default('draft')->index();
            $table->unsignedInteger('version')->default(1);
            $table->string('author_name')->nullable();
            $table->text('note')->nullable();
            $table->json('base_json');
            $table->json('board_json');
            $table->timestamp('submitted_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bot_flow_boards');
    }
};
