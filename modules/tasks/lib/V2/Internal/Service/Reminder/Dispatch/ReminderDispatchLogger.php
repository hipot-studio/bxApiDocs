<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Service\Reminder\Dispatch;

use Bitrix\Tasks\V2\Internal\LoggerInterface;
use Throwable;

final class ReminderDispatchLogger
{
	private const MARKER = 'TASKS_REMINDER_DISPATCH';

	public function __construct(
		private readonly LoggerInterface $logger,
	)
	{
	}

	public function createRunId(): string
	{
		try
		{
			return bin2hex(random_bytes(8));
		}
		catch (Throwable)
		{
			return dechex(hrtime(true));
		}
	}

	public function logRunFinished(string $runId, array $counters, int $durationMs, int $queueDelay): void
	{
		$this->write([
			'event' => 'run_finished',
			'runId' => $runId,
			'durationMs' => $durationMs,
			'queueDelaySeconds' => $queueDelay,
			'counters' => $counters,
		]);
	}

	public function logSystemError(string $runId, string $technicalKey, Throwable $throwable): void
	{
		$this->write([
			'event' => 'system_error',
			'runId' => $runId,
			'technicalKey' => $technicalKey,
			'exceptionClass' => $throwable::class,
		]);
	}

	public function logSeriesCursorRecovered(
		string $runId,
		int $reminderId,
		int $storedAt,
		?int $recoveredAt,
	): void
	{
		$this->write([
			'event' => 'series_cursor_recovered',
			'runId' => $runId,
			'reminderId' => $reminderId,
			'storedAt' => $storedAt,
			'recoveredAt' => $recoveredAt,
		]);
	}

	private function write(array $context): void
	{
		try
		{
			$this->logger->logWarning($context, self::MARKER);
		}
		catch (Throwable)
		{
		}
	}
}
