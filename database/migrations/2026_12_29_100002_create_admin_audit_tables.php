<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('admin_audit_logs', function (Blueprint $table) {
            $table->id();
            // Null for actions taken from the command line. Administrators are
            // disabled rather than deleted, so their history stays attributed.
            $table->foreignId('admin_id')->nullable()->constrained('admins')->restrictOnDelete();
            $table->string('action', 80)->index();
            $table->string('target_type', 60)->nullable();
            $table->string('target_id', 64)->nullable();
            $table->text('reason')->nullable();
            $table->json('old_values')->nullable();
            $table->json('new_values')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent', 512)->nullable();
            $table->uuid('correlation_id')->nullable()->index();
            $table->timestamp('created_at')->useCurrent()->index();
            $table->index(['target_type', 'target_id']);
        });

        Schema::create('admin_security_events', function (Blueprint $table) {
            $table->id();
            $table->string('event', 60)->index();
            $table->foreignId('admin_id')->nullable()->constrained('admins')->nullOnDelete();
            $table->string('email')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent', 512)->nullable();
            $table->timestamp('created_at')->useCurrent()->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('admin_security_events');
        Schema::dropIfExists('admin_audit_logs');
    }
};
