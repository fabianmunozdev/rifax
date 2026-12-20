<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('purchase_attempts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $table->foreignId('raffle_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('purchase_id')->nullable()->unique()->constrained()->cascadeOnDelete();
            $table->string('raffle_title')->nullable();
            $table->string('status', 20)->default('open');
            $table->string('last_step', 20);
            $table->unsignedInteger('quantity')->nullable();
            $table->timestamp('last_activity_at');
            $table->timestamps();

            $table->index(['customer_id', 'status']);
            $table->index(['status', 'last_activity_at']);
        });

        // Las reservas que ya vencieron sin pago también son compras abandonadas.
        DB::statement(<<<'SQL'
            insert into purchase_attempts
                (customer_id, raffle_id, purchase_id, raffle_title, status, last_step, quantity, last_activity_at, created_at, updated_at)
            select p.customer_id, p.raffle_id, p.id, p.raffle_title_snapshot, 'abandoned',
                case when exists (select 1 from payments where payments.purchase_id = p.id) then 'rejected' else 'payment' end,
                p.quantity, p.created_at, p.created_at, p.created_at
            from purchases p
            where p.status = 'expired'
        SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('purchase_attempts');
    }
};
