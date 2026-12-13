<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Nombres de usuario de WhatsApp: Meta identifica a cada persona con un
     * BSUID ("CO.1349…") que no cambia aunque cambie su nombre de usuario, y
     * puede no enviar el teléfono. wa_user_id guarda ese BSUID; wa_username el
     * nombre de usuario visible, solo como referencia.
     */
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->string('wa_user_id', 160)->nullable()->unique()->after('wa_id');
            $table->string('wa_username', 120)->nullable()->after('wa_user_id');
        });
    }

    public function down(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->dropUnique(['wa_user_id']);
            $table->dropColumn(['wa_user_id', 'wa_username']);
        });
    }
};
