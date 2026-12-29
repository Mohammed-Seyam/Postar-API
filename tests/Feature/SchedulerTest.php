<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Console\Scheduling\CallbackEvent;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class SchedulerTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array<string, CallbackEvent|Event>
     */
    private function scheduledEvents(): array
    {
        $this->app->make(Kernel::class)->bootstrap();

        return collect($this->app->make(Schedule::class)->events())->keyBy->description->all();
    }

    public function test_no_scheduled_task_needs_a_subprocess(): void
    {
        $events = $this->scheduledEvents();

        $this->assertNotEmpty($events);

        foreach ($events as $event) {
            $this->assertInstanceOf(CallbackEvent::class, $event, "{$event->command} would need proc_open");
        }
    }

    public function test_every_scheduled_name_is_a_registered_command(): void
    {
        $registered = Artisan::all();

        foreach (array_keys($this->scheduledEvents()) as $name) {
            $this->assertArrayHasKey(strtok($name, ' '), $registered);
        }
    }

    public function test_a_scheduled_task_really_runs_its_command(): void
    {
        DB::table('password_reset_tokens')->insert([
            'user_id' => User::factory()->create()->id,
            'token' => 'x',
            'created_at' => now()->subHours(2),
        ]);

        $event = $this->scheduledEvents()['auth:purge-expired-reset-tokens'];
        $event->run($this->app);

        $this->assertSame(0, $event->exitCode);
        $this->assertDatabaseCount('password_reset_tokens', 0);
    }

    public function test_a_failing_command_is_logged_and_marked_failed(): void
    {
        $event = $this->scheduledEvents()['backup:database --compress'];
        Artisan::command('backup:database {--compress}', fn () => 1);
        Log::spy();

        $event->run($this->app);

        $this->assertSame(1, $event->exitCode);
        Log::shouldHaveReceived('error')->once();
        Log::shouldHaveReceived('alert')->with('Database backup failed!')->once();
    }
}
