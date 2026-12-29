<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Complimentary plans. Never a row in subscriptions or transactions,
        // so they cannot be mistaken for revenue.
        Schema::create('subscription_adjustments', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $table->unsignedTinyInteger('plan_id');
            $table->dateTime('starts_at');
            $table->dateTime('ends_at')->index();
            $table->text('reason');
            $table->text('note')->nullable();
            $table->foreignId('admin_id')->constrained('admins')->restrictOnDelete();
            $table->unsignedTinyInteger('previous_plan_id');
            $table->dateTime('previous_plan_expires_at')->nullable();
            $table->dateTime('applied_at')->nullable();
            $table->dateTime('ended_at')->nullable();
            $table->dateTime('revoked_at')->nullable();
            $table->foreignId('revoked_by')->nullable()->constrained('admins')->restrictOnDelete();
            $table->text('revoke_reason')->nullable();
            // A repeated click or retried request cannot grant twice.
            $table->uuid('idempotency_key')->unique();
            $table->timestamps();
            $table->index(['user_id', 'ended_at']);
        });

        Schema::create('payment_reconciliations', function (Blueprint $table) {
            $table->id();
            $table->string('paddle_transaction_id', 100)->index();
            $table->uuid('user_id')->nullable()->index();
            $table->foreignId('admin_id')->constrained('admins')->restrictOnDelete();
            $table->text('reason');
            $table->string('outcome', 30);
            $table->string('detail', 500);
            $table->unsignedTinyInteger('plan_before')->nullable();
            $table->unsignedTinyInteger('plan_after')->nullable();
            $table->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_reconciliations');
        Schema::dropIfExists('subscription_adjustments');
    }
};
