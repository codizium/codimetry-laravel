<?php

namespace Codizium\Codimetry\Logs;

use Codizium\Codimetry\Client;
use Illuminate\Contracts\Foundation\Application;
use Monolog\Handler\AbstractProcessingHandler;
use Monolog\Level;
use Monolog\LogRecord;
use Throwable;

/**
 * The `codimetry` log channel: buffers records and sends them in batches to POST /api/v1/logs
 * (needs a key with the `logs` scope). Flushed every `batch` lines, when a request or job ends,
 * and when PHP shuts down. Sending never throws and never logs, so it cannot loop.
 */
class LogHandler extends AbstractProcessingHandler
{
    /** @var list<array<string, mixed>> */
    private array $buffer = [];

    private bool $sending = false;

    public function __construct(
        private Application $app,
        private Client $client,
        private int $batch = 100,
        int|string|Level $level = Level::Debug,
    ) {
        parent::__construct($level, bubble: true);
    }

    protected function write(LogRecord $record): void
    {
        if ($this->sending || ! $this->client->enabled() || $this->isIntakeRequest()) {
            return;
        }

        $this->buffer[] = array_filter([
            'timestamp' => $record->datetime->format('Y-m-d\TH:i:s.uP'),
            'level' => strtolower($record->level->getName()),
            'message' => $record->message,
            'channel' => $record->channel,
            'context' => $this->context([...$record->context, ...$record->extra]) ?: null,
            'host' => gethostname() ?: null,
        ], fn ($v) => $v !== null);

        if (count($this->buffer) >= $this->batch) {
            $this->flush();
        }
    }

    public function flush(): void
    {
        if ($this->buffer === [] || $this->sending) {
            return;
        }
        [$lines, $this->buffer] = [$this->buffer, []];
        $this->sending = true;
        try {
            $this->client->logs($lines);
        } catch (Throwable) {
            // Dropped: logging must never break the app, and must not log about itself.
        } finally {
            $this->sending = false;
        }
    }

    public function close(): void
    {
        $this->flush();
        parent::close();
    }

    public function reset(): void
    {
        $this->flush();
        parent::reset();
    }

    /**
     * Exceptions become one line of text; objects their class name. Codimetry masks secrets.
     *
     * @param  array<mixed>  $context
     * @return array<string, mixed>
     */
    private function context(array $context): array
    {
        $out = [];
        foreach ($context as $key => $value) {
            $out[(string) $key] = match (true) {
                $value instanceof Throwable => get_class($value).': '.$value->getMessage().' at '.$value->getFile().':'.$value->getLine(),
                $value instanceof \Stringable => (string) $value,
                is_object($value) => method_exists($value, 'toArray') ? $value->toArray() : get_class($value),
                is_resource($value) => 'resource',
                default => $value,
            };
        }

        return $out;
    }

    /** Lines logged while Codimetry handles our own report would be sent back to it, forever. */
    private function isIntakeRequest(): bool
    {
        try {
            return ! $this->app->runningInConsole() && $this->app->bound('request')
                && $this->app->make('request')->headers->has(Client::REPORT_HEADER);
        } catch (Throwable) {
            return false;
        }
    }
}
