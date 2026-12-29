<?php

namespace Tests\Feature;

use App\Support\AccountLog;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class AccountFailureLogTest extends TestCase
{
    private string $path;

    protected function setUp(): void
    {
        parent::setUp();

        $this->path = storage_path('framework/testing/accounts-test.log');
        @unlink($this->path);
        config(['logging.channels.accounts.path' => $this->path]);
        Log::forgetChannel('accounts');
    }

    protected function tearDown(): void
    {
        Log::forgetChannel('accounts');
        @unlink($this->path);
        parent::tearDown();
    }

    public function test_a_failed_instagram_callback_is_written_to_the_accounts_log(): void
    {
        $this->get('/api/auth/instagram/callback?code=abc')->assertRedirect();

        $this->assertStringContainsString(
            'instagram connect failed: Missing state parameter.',
            file_get_contents($this->path)
        );
    }

    public function test_a_denied_authorization_is_written_to_the_accounts_log(): void
    {
        $this->get('/api/auth/instagram/callback?error=access_denied')->assertRedirect();

        $this->assertStringContainsString('authorization denied', file_get_contents($this->path));
    }

    public function test_secrets_are_redacted(): void
    {
        AccountLog::failure('instagram', 'connect', new \RuntimeException(
            'cURL error for https://graph.instagram.com/access_token?client_secret=s3cret&access_token=t0ken'
        ));

        $log = file_get_contents($this->path);
        $this->assertStringNotContainsString('s3cret', $log);
        $this->assertStringNotContainsString('t0ken', $log);
        $this->assertStringContainsString('client_secret=[redacted]', $log);
    }
}
