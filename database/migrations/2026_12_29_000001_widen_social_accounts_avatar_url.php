<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Instagram profile picture URLs are signed CDN links that run past the
     * old 512 characters, which made connecting an account fail.
     */
    public function up(): void
    {
        Schema::table('social_accounts', function (Blueprint $table) {
            $table->text('avatar_url')->nullable()->change();
        });
    }

    public function down(): void
    {
        // Left as text: narrowing it again would fail on the longer URLs
        // saved since.
    }
};
