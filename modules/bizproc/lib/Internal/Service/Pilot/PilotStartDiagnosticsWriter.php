<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\Pilot;

use Bitrix\Bizproc\Internal\Entity\WorkflowTemplate\VersionChoice;
use Bitrix\Bizproc\Internal\Model\Pilot\WorkflowPilotGapTable;
use Bitrix\Bizproc\Internal\Model\Pilot\WorkflowPilotStateTable;
use Bitrix\Bizproc\Internal\Service\StartStat\PortalDate;
use Bitrix\Main\Application;
use Bitrix\Main\Data\ManagedCache;
use Bitrix\Main\Diag\LoggerFactory;
use Bitrix\Main\ORM\Data\AddStrategy;
use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\Type\Date;
use Bitrix\Main\Type\DateTime;
use Psr\Log\LoggerInterface;

/**
 * The marks of one start: why this instance runs the version it runs. The row appears exactly where the
 * audience of the pilot was really asked about, and the type says so - a choice carrying no check has
 * nothing to record, and the writer leaves before it reads the readiness of the storage or touches a
 * table. That is what keeps the ordinary start of a portal as cheap as it was.
 *
 * The moment of the start comes from the caller and is never taken here: the state of the instance and
 * its marks belong to one start, and a second reading of the clock would put them into different days
 * of a report at midnight.
 *
 * Everything below the check is best-effort. For the employee the start is an ordinary one, and no
 * failure of the diagnostics may reach it - neither the failure of the marks, nor of the gap, nor of the
 * log. A failed write leaves the calendar day of the start in {@see WorkflowPilotGapTable}, and the
 * reader reports every period touching that day incomplete instead of counting it.
 *
 * The marks are written by an insert that ignores the conflict of the key: a repeated, a deferred or a
 * service start of the same identifier meets the primary key and leaves the row as it is. The first marks
 * of an instance are therefore kept, and a repeated call is neither an error of the base nor a gap of the day.
 */
class PilotStartDiagnosticsWriter
{
	/**
	 * The shared memory of the days already marked incomplete. Public so that a test can drop what the
	 * portal remembers, the same way the invalidation of any other stored answer is reachable.
	 */
	public const FAILURE_CACHE_ID = 'bizproc_pilot_start_diagnostics_failure';

	private const LOGGER_ID = 'bizproc.pilot';

	/**
	 * The lifetime is a backstop: the day stored beside the mark is what really ends it, so a mark made
	 * before midnight stops being an answer as soon as the portal enters the next day.
	 */
	private const CACHE_TTL = 86400;

	/**
	 * A failure of the gap is a base in trouble, so the next attempt and the next critical record wait:
	 * a diagnostics of a start must not turn one incident into two.
	 */
	private const RETRY_INTERVAL = 60;

	private ?ManagedCache $managedCache;

	/** @var array{markedDay?: string, attemptedAt?: int}|null */
	private ?array $failureState = null;

	/**
	 * The store of the shared memory is given from outside: the start of a portal builds the writer in
	 * CBPRuntime and hands it the one the kernel holds. Left out, it is taken from the application on
	 * first use - the path of a direct call, where there is no composition to take it from.
	 */
	public function __construct(?ManagedCache $managedCache = null)
	{
		$this->managedCache = $managedCache;
	}

	public function record(string $workflowId, VersionChoice $choice, DateTime $startedAt): void
	{
		if ($choice->audienceCheck === null)
		{
			return;
		}

		try
		{
			$this->write($workflowId, $choice, $startedAt);
		}
		catch (\Throwable $exception)
		{
			$this->registerFailure($startedAt, $exception);
		}
	}

	protected function isDiagnosticsReady(): bool
	{
		return PilotDiagnosticsReadiness::isReady();
	}

	/**
	 * Called for a checked choice alone, so the answer of the audience is always there to be stored.
	 */
	protected function writeMarks(string $workflowId, VersionChoice $choice, DateTime $startedAt): void
	{
		$this->insertIgnore(
			WorkflowPilotStateTable::class,
			[
				'WORKFLOW_ID' => $workflowId,
				'STARTED_AT' => $startedAt,
				'IS_PILOT_SCHEME' => $choice->isPilot ? 'Y' : 'N',
				'PILOT_AUDIENCE_MATCH' => $choice->audienceCheck->value,
				'SCHEME_REVISION' => $choice->revision,
				'SURFACE' => $choice->surface,
			],
		);
	}

	protected function writeGap(Date $day, DateTime $recordedAt): void
	{
		$this->insertIgnore(
			WorkflowPilotGapTable::class,
			['FAILURE_DAY' => $day, 'RECORDED_AT' => $recordedAt],
		);
	}

	protected function now(): DateTime
	{
		return new DateTime();
	}

	/**
	 * Null while the logger is switched off in the registry: there is nothing to write the diagnostics
	 * to, so the caller skips it instead of feeding a NullLogger.
	 */
	protected function getLogger(): ?LoggerInterface
	{
		return (new LoggerFactory(alwaysReturnLogger: false))->createById(self::LOGGER_ID);
	}

	/**
	 * An empty option is not a failure: the storage is not declared ready yet, so the reader already
	 * calls the whole period incomplete and a gap of the day would add nothing to that answer.
	 */
	private function write(string $workflowId, VersionChoice $choice, DateTime $startedAt): void
	{
		$workflowId = trim($workflowId);
		if ($workflowId === '' || !$this->isDiagnosticsReady())
		{
			return;
		}

		$this->writeMarks($workflowId, $choice, $startedAt);
	}

	private function registerFailure(DateTime $startedAt, \Throwable $exception): void
	{
		try
		{
			$this->markIncompleteDay($startedAt, $exception);
		}
		catch (\Throwable)
		{
			// the last line of the containment: a start is not failed by the diagnostics of a start
		}
	}

	private function markIncompleteDay(DateTime $startedAt, \Throwable $exception): void
	{
		$day = PortalDate::of($startedAt);
		$dayKey = $day->format('Y-m-d');
		$state = $this->failureState();

		if (($state['markedDay'] ?? '') === $dayKey)
		{
			return;
		}

		$now = $this->now();
		$attemptedAt = (int)($state['attemptedAt'] ?? 0);
		if ($attemptedAt > 0 && ($now->getTimestamp() - $attemptedAt) < self::RETRY_INTERVAL)
		{
			return;
		}

		try
		{
			$this->writeGap($day, $now);
			$this->rememberFailureState(['markedDay' => $dayKey]);
			$this->logFailure(
				'Bizproc pilot start diagnostics could not be written for {day}: {message}',
				$dayKey,
				$exception,
			);
		}
		catch (\Throwable $gapFailure)
		{
			$this->rememberFailureState([
				'markedDay' => $state['markedDay'] ?? '',
				'attemptedAt' => $now->getTimestamp(),
			]);
			$this->logFailure(
				'Bizproc pilot start diagnostics could not mark {day} incomplete: {message}',
				$dayKey,
				$gapFailure,
			);
		}
	}

	/**
	 * The row of the key already in place is kept as it is; nothing is read back after the insert.
	 *
	 * @param class-string<DataManager> $dataClass
	 * @param array<string, mixed> $row every column of the row, given explicitly
	 */
	private function insertIgnore(string $dataClass, array $row): void
	{
		(new AddStrategy\InsertIgnore($dataClass::getEntity()))->addMulti([$row]);
	}

	/**
	 * @return array{markedDay?: string, attemptedAt?: int}
	 */
	private function failureState(): array
	{
		if ($this->failureState !== null)
		{
			return $this->failureState;
		}

		$stored = $this->cache()->read(self::CACHE_TTL, self::FAILURE_CACHE_ID)
			? $this->cache()->get(self::FAILURE_CACHE_ID)
			: null
		;

		return $this->failureState = is_array($stored) ? $stored : [];
	}

	/**
	 * @param array{markedDay?: string, attemptedAt?: int} $state
	 */
	private function rememberFailureState(array $state): void
	{
		$this->failureState = $state;

		$cache = $this->cache();
		$cache->read(self::CACHE_TTL, self::FAILURE_CACHE_ID);
		$cache->setImmediate(self::FAILURE_CACHE_ID, $state);
	}

	private function logFailure(string $message, string $day, \Throwable $exception): void
	{
		$this->getLogger()?->critical($message, ['day' => $day, 'message' => $exception->getMessage()]);
	}

	private function cache(): ManagedCache
	{
		return $this->managedCache ??= Application::getInstance()->getManagedCache();
	}
}
