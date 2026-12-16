<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Marca cuándo el cliente escribió su nombre para el boleto. Sin esta marca
     * no se puede distinguir un nombre escrito por él de su nombre de perfil
     * de WhatsApp cuando ambos coinciden.
     */
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table): void {
            $table->timestamp('name_confirmed_at')->nullable()->after('name');
        });

        // Quien ya dio su cédula ya pasó por el registro con su nombre.
        DB::table('customers')
            ->whereNotNull('document_number')
            ->whereNotNull('name')
            ->update(['name_confirmed_at' => DB::raw('coalesce(accepted_privacy_at, updated_at)')]);
    }

    public function down(): void
    {
        Schema::table('customers', function (Blueprint $table): void {
            $table->dropColumn('name_confirmed_at');
        });
    }
};
