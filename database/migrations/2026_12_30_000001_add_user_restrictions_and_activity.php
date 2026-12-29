<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_restrictions', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('type', 20); // suspension | ban
            $table->text('reason');
            $table->foreignId('admin_id')->constrained('admins')->restrictOnDelete();
            $table->timestamp('starts_at')->useCurrent();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->foreignId('revoked_by')->nullable()->constrained('admins')->restrictOnDelete();
            $table->text('revoke_reason')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'revoked_at']);
        });

        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('last_login_at')->nullable();
            $table->timestamp('last_active_at')->nullable()->index();
        });

        Schema::create('user_activity_days', function (Blueprint $table) {
            $table->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $table->date('date');
            $table->primary(['user_id', 'date']);
            $table->index('date');
        });

        // Past sign-ins were never stored. Posts are the only history there is.
        DB::table('user_activity_days')->insertUsing(
            ['user_id', 'date'],
            DB::table('posts')->selectRaw('user_id, DATE(created_at)')->whereNotNull('created_at')->distinct(),
        );

        DB::table('posts')->selectRaw('user_id, MAX(created_at) as latest')->groupBy('user_id')->orderBy('user_id')
            ->each(fn ($row) => DB::table('users')->where('id', $row->user_id)->update(['last_active_at' => $row->latest]));
    }

    public function down(): void
    {
        Schema::dropIfExists('user_activity_days');
        Schema::table('users', function (Blueprint $table) {
            $table->dropIndex(['last_active_at']);
            $table->dropColumn(['last_login_at', 'last_active_at']);
        });
        Schema::dropIfExists('user_restrictions');
    }
};
