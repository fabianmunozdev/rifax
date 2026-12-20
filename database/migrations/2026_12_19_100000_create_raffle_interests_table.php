<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('raffle_interests', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();
            // Vacío mientras la próxima rifa no esté creada en el panel.
            $table->foreignId('raffle_id')->nullable()->constrained()->nullOnDelete();
            $table->string('raffle_title')->nullable();
            $table->string('name')->nullable();
            $table->string('phone')->nullable();
            $table->unsignedSmallInteger('discount_percent');
            $table->timestamps();

            $table->index(['customer_id', 'raffle_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('raffle_interests');
    }
};
