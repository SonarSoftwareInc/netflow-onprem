<?php

namespace Tests\Feature;

use Illuminate\Console\Scheduling\Schedule;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

final class ScheduleTest extends TestCase
{
    #[Test]
    #[TestWith(["sonar:post:data-usage", "* * * * *"])]
    #[TestWith(["sonar:netflow:expire", "0 0 * * *"])]
    public function recurring_commands_are_scheduled(string $command, string $expression): void
    {
        // The console routes, which hold the schedule, are only loaded once a command has been run
        $this->artisan("schedule:list")->assertSuccessful();

        $events = array_filter(
            app(Schedule::class)->events(),
            fn ($event) => str_ends_with($event->command, $command)
        );

        $this->assertSame([$expression], array_values(array_map(fn ($event) => $event->expression, $events)));
    }
}
