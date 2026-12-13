<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Antes solo se aceptaban 6 tipos: una nota de voz, un sticker o el botón
     * de una plantilla hacían fallar el guardado y el mensaje se perdía.
     */
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement('alter table whatsapp_messages drop constraint if exists whatsapp_messages_message_type_check');
        DB::statement("
            alter table whatsapp_messages
            add constraint whatsapp_messages_message_type_check
            check (message_type in ('text', 'image', 'template', 'interactive', 'document', 'button', 'audio', 'video', 'sticker', 'location', 'contacts', 'reaction', 'system', 'unsupported', 'other'))
        ");
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement("update whatsapp_messages set message_type = 'other' where message_type not in ('text', 'image', 'template', 'interactive', 'document', 'other')");
        DB::statement('alter table whatsapp_messages drop constraint if exists whatsapp_messages_message_type_check');
        DB::statement("
            alter table whatsapp_messages
            add constraint whatsapp_messages_message_type_check
            check (message_type in ('text', 'image', 'template', 'interactive', 'document', 'other'))
        ");
    }
};
