<?php

namespace Codizium\Codimetry\Health\Checks;

use Codizium\Codimetry\Health\Check;
use Codizium\Codimetry\Health\Result;
use Illuminate\Database\DatabaseManager;
use Throwable;

class DatabaseCheck implements Check
{
    public function __construct(private DatabaseManager $db, private ?string $connection = null) {}

    public function run(): Result
    {
        $start = hrtime(true);
        try {
            $this->db->connection($this->connection)->select('select 1');
        } catch (Throwable $e) {
            return Result::failing(class_basename($e).': '.$e->getMessage());
        }

        return Result::ok(['latency_ms' => (int) round((hrtime(true) - $start) / 1e6)]);
    }
}
