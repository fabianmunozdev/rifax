<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Nombre de perfil de WhatsApp, separado del nombre que el cliente da para
     * su boleto (customers.name), que no se debe sobrescribir.
     */
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table): void {
            $table->string('wa_profile_name')->nullable()->after('wa_username');
        });
    }

    public function down(): void
    {
        Schema::table('customers', function (Blueprint $table): void {
            $table->dropColumn('wa_profile_name');
        });
    }
};
