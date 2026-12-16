<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Evidencia de la autorización de tratamiento de datos (Ley 1581 de 2012):
     * quién respondió, qué se le mostró, qué respondió, cuándo y por qué canal.
     * Cada respuesta queda como un registro nuevo; nunca se edita ni se borra.
     */
    public function up(): void
    {
        Schema::create('privacy_consents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $table->string('decision', 20);
            $table->string('channel', 20);
            $table->foreignId('whatsapp_message_id')->nullable()->constrained()->nullOnDelete();
            $table->string('provider_message_id')->nullable();
            $table->text('response_text')->nullable();
            $table->text('prompt_text')->nullable();
            $table->string('policy_url')->nullable();
            $table->string('policy_version', 64)->nullable();
            $table->timestamp('policy_updated_at')->nullable();
            $table->string('wa_phone')->nullable();
            $table->string('wa_user_id', 160)->nullable();
            $table->string('wa_username', 120)->nullable();
            $table->string('wa_profile_name')->nullable();
            $table->timestamp('provider_timestamp')->nullable();
            $table->boolean('signature_verified')->default(false);
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->timestamp('recorded_at');
            $table->timestamps();

            $table->index(['customer_id', 'recorded_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('privacy_consents');
    }
};
