<?php

namespace Codizium\Codimetry\Scheduling;

use DateTimeZone;
use Illuminate\Console\Scheduling\Schedule;

/** Reads the application's schedule into the task list the check-ins sync API expects. */
class ScheduleInspector
{
    public function __construct(private Schedule $schedule, private ScheduleMonitor $monitor, private string $defaultTimezone = 'UTC') {}

    /**
     * @return array{tasks: list<array{slug:string,name:string,schedule:string,timezone:string,grace_seconds?:int}>, skipped: list<string>}
     */
    public function tasks(): array
    {
        $tasks = [];
        $skipped = [];
        foreach ($this->schedule->events() as $event) {
            $name = $this->monitor->nameFor($event) ?? 'Unnamed closure';
            $slug = $this->monitor->slugFor($event);
            if ($slug === null) {
                if (! str_starts_with($name, ScheduleMonitor::REPORT_COMMAND)) {
                    $skipped[] = "{$name} (no name, or excluded)";
                }

                continue;
            }
            if (isset($tasks[$slug])) {
                $skipped[] = "{$name} (same slug '{$slug}' as another task; give one ->codimetry('other-slug'))";

                continue;
            }
            $timezone = $event->timezone instanceof DateTimeZone ? $event->timezone->getName() : ($event->timezone ?: $this->defaultTimezone);
            $tasks[$slug] = array_filter([
                'slug' => $slug,
                'name' => mb_substr($name, 0, 120),
                'schedule' => $event->expression,
                'timezone' => $timezone,
                'grace_seconds' => $this->monitor->graceFor($event),
            ], fn ($v) => $v !== null);
        }

        return ['tasks' => array_values($tasks), 'skipped' => $skipped];
    }
}
