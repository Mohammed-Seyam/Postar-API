<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A target the platform refused because of a quota stays "pending" with the time
 * to try again (deferred_until) and why (deferred_reason).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('post_targets', function (Blueprint $table) {
            $table->dateTime('deferred_until')->nullable()->after('error_message')->index();
            $table->string('deferred_reason', 60)->nullable()->after('deferred_until');
        });
    }

    public function down(): void
    {
        Schema::table('post_targets', function (Blueprint $table) {
            $table->dropIndex(['deferred_until']);
            $table->dropColumn(['deferred_until', 'deferred_reason']);
        });
    }
};
