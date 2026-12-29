<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class AvatarUrlColumnTest extends TestCase
{
    use RefreshDatabase;

    // SQLite ignores string lengths, so check the column type itself.
    public function test_avatar_url_has_no_length_limit(): void
    {
        $this->assertSame('text', Schema::getColumnType('social_accounts', 'avatar_url'));
    }
}
