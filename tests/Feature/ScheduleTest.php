<?php

namespace Tests\Feature;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ScheduleTest extends TestCase
{
    use RefreshDatabase;

    private function scheduled(): array
    {
        return collect(app(Schedule::class)->events())->map(fn ($e) => $e->command.' | '.$e->expression)->all();
    }

    public function test_the_scheduler_re_probes_the_domains_hourly_and_drains_the_queue_every_minute(): void
    {
        $events = implode("\n", $this->scheduled());

        $this->assertMatchesRegularExpression('/domains:reverify \| 0 \* \* \* \*/', $events);
        $this->assertMatchesRegularExpression('/queue:work --stop-when-empty --max-time=55 \| \* \* \* \* \*/', $events);
        $this->assertMatchesRegularExpression('/queue:prune-failed --hours=168 \| 0 0 \* \* \*/', $events);
    }

    public function test_the_database_queue_has_its_tables(): void
    {
        $this->assertTrue(Schema::hasTable('jobs'));
        $this->assertTrue(Schema::hasTable('failed_jobs'));
        $this->assertSame('database', config('queue.connections.database.driver'));
        Queue::fake(); // the tests themselves run on the sync driver
        $this->assertSame('sync', config('queue.default'));
    }
}
