<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Monolog\Formatter\JsonFormatter;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\LogRecord;

trait ReadsLogs
{
    /** @return list<LogRecord> */
    private function logRecords(): array
    {
        /** @var TestHandler $logs */
        $logs = static::getContainer()->get('monolog.handler.test_records');

        // Doctrine logs the parameters of its queries only in debug.
        return array_values(array_filter($logs->getRecords(), static fn (LogRecord $record): bool => 'doctrine' !== $record->channel));
    }

    /** @return list<array{Level, string, array<string, mixed>}> */
    private function logRecordsOf(string $channel): array
    {
        return array_values(array_map(
            static fn (LogRecord $record): array => [$record->level, $record->message, $record->context],
            array_filter($this->logRecords(), static fn (LogRecord $record): bool => $channel === $record->channel),
        ));
    }

    private function assertNotLogged(string $secret): void
    {
        $formatter = new JsonFormatter(includeStacktraces: true);
        self::assertNotEmpty($this->logRecords());

        foreach ($this->logRecords() as $record) {
            self::assertStringNotContainsString($secret, $formatter->format($record));
        }
    }
}
