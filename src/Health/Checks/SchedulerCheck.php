<?php

namespace Codizium\Codimetry\Health\Checks;

use Codizium\Codimetry\Health\Check;
use Codizium\Codimetry\Health\Result;
use Codizium\Codimetry\Scheduling\ScheduleMonitor;
use Illuminate\Support\Carbon;

/**
 * Is `schedule:run` still being called? The SDK's listener records when any scheduled task last
 * started; codimetry:report itself is scheduled every minute, so a healthy scheduler is never stale.
 */
class SchedulerCheck implements Check
{
    public function __construct(private ScheduleMonitor $monitor, private int $staleAfter = 180) {}

    public function run(): ?Result
    {
        $last = $this->monitor->lastRunAt();
        if ($last === null) {
            return null; // Never seen a run: the scheduler may simply not be used here.
        }
        $data = ['last_run_at' => Carbon::createFromTimestamp($last)->toIso8601String()];
        $age = time() - $last;

        return $age > $this->staleAfter
            ? Result::degraded("No scheduled task has started for {$age}s. Is the scheduler running?", $data)
            : Result::ok($data);
    }
}
