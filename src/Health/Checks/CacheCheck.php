<?php

namespace Codizium\Codimetry\Health\Checks;

use Codizium\Codimetry\Health\Check;
use Codizium\Codimetry\Health\Result;
use Illuminate\Cache\CacheManager;
use Illuminate\Support\Str;
use Throwable;

/** Writes, reads and deletes a random key, so a read-only or full cache shows up. */
class CacheCheck implements Check
{
    public function __construct(private CacheManager $cache, private ?string $store = null) {}

    public function run(): Result
    {
        $key = 'codimetry:health:'.Str::random(12);
        $value = Str::random(16);
        $start = hrtime(true);
        try {
            $store = $this->cache->store($this->store);
            $store->put($key, $value, 30);
            $read = $store->get($key);
            $store->forget($key);
        } catch (Throwable $e) {
            return Result::failing(class_basename($e).': '.$e->getMessage());
        }
        $latency = (int) round((hrtime(true) - $start) / 1e6);

        return $read === $value
            ? Result::ok(['latency_ms' => $latency])
            : Result::failing('Value written to the cache could not be read back.', ['latency_ms' => $latency]);
    }
}
