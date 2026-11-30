<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Advanced YouTube analytics (Pro plan): watch time, average view percentage
 * and subscribers gained per video, from the YouTube Analytics API.
 * Average view duration is stored in the existing avg_watch_time_ms column.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('post_analytics', function (Blueprint $table) {
            $table->bigInteger('watch_time_minutes')->default(0)->after('avg_watch_time_ms');
            $table->decimal('avg_view_percentage', 5, 2)->default(0)->after('watch_time_minutes');
            $table->integer('subscribers_gained')->default(0)->after('avg_view_percentage');
            $table->dateTime('advanced_fetched_at')->nullable()->after('subscribers_gained');
        });
    }

    public function down(): void
    {
        Schema::table('post_analytics', function (Blueprint $table) {
            $table->dropColumn(['watch_time_minutes', 'avg_view_percentage', 'subscribers_gained', 'advanced_fetched_at']);
        });
    }
};
