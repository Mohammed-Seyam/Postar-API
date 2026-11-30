<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Multiple accounts per platform (docs/MULTI_ACCOUNT_PLAN.md, phase 1).
 *
 *  - label: optional user-chosen name for an account ("Brand", "Personal").
 *  - is_default: pre-selected account for its platform in the scheduler.
 *  - unique (platform, platform_user_id): one external account can belong to
 *    only one Postar user. Soft-deleted rows count, matching the existing
 *    "already linked" rule. If duplicates already exist (possible through the
 *    old TikTok check that ignored soft-deleted rows) they are logged and the
 *    index is skipped, so the migration never deletes data.
 */
return new class extends Migration
{
    private const UNIQUE_INDEX = 'social_accounts_platform_user_unique';

    public function up(): void
    {
        Schema::table('social_accounts', function (Blueprint $table) {
            $table->string('label', 60)->nullable()->after('account_name');
            $table->boolean('is_default')->default(false)->after('is_active');
        });

        $duplicates = DB::table('social_accounts')
            ->select('platform', 'platform_user_id', DB::raw('COUNT(*) as total'))
            ->groupBy('platform', 'platform_user_id')
            ->having('total', '>', 1)
            ->get();

        if ($duplicates->isNotEmpty()) {
            Log::warning('multi_account_support: duplicate social accounts found; unique index NOT created. Resolve them and add the index manually.', [
                'duplicates' => $duplicates->toArray(),
            ]);

            return;
        }

        Schema::table('social_accounts', function (Blueprint $table) {
            $table->unique(['platform', 'platform_user_id'], self::UNIQUE_INDEX);
        });
    }

    public function down(): void
    {
        $hasIndex = collect(Schema::getIndexes('social_accounts'))
            ->contains(fn (array $index) => $index['name'] === self::UNIQUE_INDEX);

        Schema::table('social_accounts', function (Blueprint $table) use ($hasIndex) {
            if ($hasIndex) {
                $table->dropUnique(self::UNIQUE_INDEX);
            }
            $table->dropColumn(['label', 'is_default']);
        });
    }
};
