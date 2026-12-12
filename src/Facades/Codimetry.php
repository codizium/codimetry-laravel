<?php

namespace Codizium\Codimetry\Facades;

use Illuminate\Support\Facades\Facade;

/**
 * @method static \Codizium\Codimetry\Codimetry check(string $name, \Closure|\Codizium\Codimetry\Health\Check $check)
 * @method static array report()
 * @method static \Illuminate\Http\Client\Response sendReport(?array $report = null)
 * @method static \Illuminate\Http\Client\Response checkIn(string $slug, string $state = 'success', ?int $durationMs = null, ?string $message = null)
 * @method static mixed monitor(string $slug, \Closure $work)
 * @method static \Illuminate\Http\Client\Response release(array $release)
 * @method static \Codizium\Codimetry\Client client()
 *
 * @see \Codizium\Codimetry\Codimetry
 */
class Codimetry extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return \Codizium\Codimetry\Codimetry::class;
    }
}
