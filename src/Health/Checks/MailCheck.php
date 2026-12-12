<?php

namespace Codizium\Codimetry\Health\Checks;

use Codizium\Codimetry\Health\Check;
use Codizium\Codimetry\Health\Result;
use Illuminate\Contracts\Config\Repository as Config;

/** For SMTP mailers: can we open a TCP connection to the mail host? Other transports are skipped. */
class MailCheck implements Check
{
    public function __construct(private Config $config) {}

    public function run(): ?Result
    {
        $mailer = $this->config->get('mail.mailers.'.$this->config->get('mail.default'), []);
        if (($mailer['transport'] ?? null) !== 'smtp' || blank($mailer['host'] ?? null)) {
            return null;
        }
        $host = (string) $mailer['host'];
        $port = (int) ($mailer['port'] ?? 587);
        $start = hrtime(true);
        $socket = @fsockopen($host, $port, $errno, $error, 3.0);
        if ($socket === false) {
            return Result::failing("Cannot connect to {$host}:{$port}: {$error}");
        }
        fclose($socket);

        return Result::ok(['latency_ms' => (int) round((hrtime(true) - $start) / 1e6)]);
    }
}
