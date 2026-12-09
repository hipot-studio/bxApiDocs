<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Service\WorkflowTemplate;

use Bitrix\Bizproc\Infrastructure\Stepper\ForgottenBulkActionStepper;
use Bitrix\Bizproc\Internal\Model\AutomationStat\ForgottenBulkJobTable;
use Bitrix\Bizproc\Internal\Service\AutomationStat\HealthScope;
use Bitrix\Bizproc\Public\Command\Task\ReplaceWorkflowTaskUsersCommand\ReplaceWorkflowTaskUsersCommand;
use Bitrix\Bizproc\Public\Command\Task\ReplaceWorkflowTaskUsersCommand\ReplaceWorkflowTaskUsersCommandResult;
use Bitrix\Bizproc\Public\Command\Workflow\TerminateWorkflowCommand\TerminateWorkflowCommand;
use Bitrix\Bizproc\Public\Command\Workflow\TerminateWorkflowCommand\TerminateWorkflowCommandResult;
use Bitrix\Bizproc\Public\Feature\Template\AutomationHealthFlag;
use Bitrix\Main\Application;
use Bitrix\Main\Config\Feature;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Diag\ExceptionHandlerLog;
use Bitrix\Main\Error;
use Bitrix\Main\Loader;
use Bitrix\Main\Result;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\UserTable;

/**
 * A bulk action of an administrator of the processes over the selected forgotten processes of one template: the
 * stop of them or the hand-over of their tasks to one employee.
 *
 * The request only checks and writes the job; the processes are handled in the background, a portion after a
 * portion, by runStep(), which the stepper calls and nothing else. Every check that may have gone stale since
 * the start is repeated before each portion, and each portion is narrowed down to the processes still forgotten
 * in the template, so a process that finished, moved or was touched meanwhile is left as it is.
 *
 * The service is made for the initiator of the job: a job of somebody else is neither shown nor stepped.
 */
final class ForgottenBulkActionService
{
	/** The most processes one action takes. */
	public const LIMIT = 100;

	/** A running job of the initiator younger than this refuses a new one; an older one counts as stuck. */
	public const BUSY_SECONDS = 3600;

	public const ERROR_ACCESS_DENIED = 'BIZPROC_FORGOTTEN_BULK_ACCESS_DENIED';
	public const ERROR_BAD_REQUEST = 'BIZPROC_FORGOTTEN_BULK_BAD_REQUEST';
	public const ERROR_LIMIT = 'BIZPROC_FORGOTTEN_BULK_LIMIT';
	public const ERROR_BAD_USER = 'BIZPROC_FORGOTTEN_BULK_BAD_USER';
	public const ERROR_BUSY = 'BIZPROC_FORGOTTEN_BULK_BUSY';

	private const MODULE_ID = 'bizproc';
	private const LOCK_PREFIX = 'bizproc_forgotten_bulk_';
	private const WORKFLOW_ID_PATTERN = '/^[A-Za-z0-9.]{1,32}$/';

	private const STEP_SECONDS_OPTION = 'forgotten_bulk_step_seconds';
	private const DEFAULT_STEP_SECONDS = 15;
	private const BATCH_SIZE_OPTION = 'forgotten_bulk_batch_size';
	private const DEFAULT_BATCH_SIZE = 10;

	private readonly HealthScope $scope;
	private readonly ForgottenWorkflowCounterService $counter;
	private bool $isFailureLogged = false;

	/**
	 * @param int $userId the initiator of the action
	 */
	public function __construct(
		private readonly int $userId,
		?HealthScope $scope = null,
		?ForgottenWorkflowCounterService $counter = null,
	)
	{
		$this->scope = $scope ?? new HealthScope($userId);
		$this->counter = $counter ?? new ForgottenWorkflowCounterService();
	}

	/** The service of the initiator of the job, for the background step; null when there is no such job. */
	public static function forJob(int $jobId): ?self
	{
		$row = self::readJob($jobId);

		return $row ? new self((int)$row['USER_ID']) : null;
	}

	/** Whether the user may get the tasks: an active employee of the company, not an external user. */
	public static function isAllowedTarget(int $userId): bool
	{
		if (!self::isActiveUser($userId))
		{
			return false;
		}

		return !Loader::includeModule('intranet') || \Bitrix\Intranet\Util::isIntranetUser($userId);
	}

	/** Whether the initiator may run bulk actions at all: an administrator of the processes. */
	public function isAllowed(): bool
	{
		return $this->userId > 0 && (new \CBPWorkflowTemplateUser($this->userId))->isAdmin();
	}

	/**
	 * Checks the action and writes its job for the background. No process is changed here.
	 *
	 * @param array $workflowIds IDs of the selected processes
	 * @param string $operation stop or delegate
	 * @param int $toUserId the employee the tasks go to, for delegate
	 *
	 * @return Result data ['jobId' => int] on success; the first failed check otherwise
	 */
	public function start(int $templateId, array $workflowIds, string $operation, int $toUserId = 0): Result
	{
		$result = new Result();

		if (!$this->isAllowed() || $this->scope->filterTemplateIds([$templateId]) === [])
		{
			return $result->addError(new Error('Access denied', self::ERROR_ACCESS_DENIED));
		}

		$ids = self::normalizeWorkflowIds($workflowIds);
		if (!self::isOperation($operation) || $ids === null || $ids === [])
		{
			return $result->addError(new Error('Bad request', self::ERROR_BAD_REQUEST));
		}

		if (count($ids) > self::LIMIT)
		{
			return $result->addError(new Error(
				'More processes than the limit of ' . self::LIMIT,
				self::ERROR_LIMIT,
				['limit' => self::LIMIT],
			));
		}

		$isDelegation = $operation === ForgottenBulkJobTable::OPERATION_DELEGATE;
		if ($isDelegation && !self::isAllowedTarget($toUserId))
		{
			return $result->addError(new Error('The employee may not get the tasks', self::ERROR_BAD_USER));
		}

		$connection = Application::getConnection();
		$lockName = self::LOCK_PREFIX . $this->userId;
		if (!$connection->lock($lockName, 0))
		{
			return $result->addError(new Error('Another action of the user is being started', self::ERROR_BUSY));
		}

		try
		{
			if ($this->hasRunningJob())
			{
				return $result->addError(new Error('Another action of the user is running', self::ERROR_BUSY));
			}

			$now = new DateTime();
			$addResult = ForgottenBulkJobTable::add([
				'USER_ID' => $this->userId,
				'TEMPLATE_ID' => $templateId,
				'OPERATION' => $operation,
				'TO_USER_ID' => $isDelegation ? $toUserId : null,
				'ITEMS' => array_fill_keys($ids, ForgottenBulkJobTable::ITEM_PENDING),
				'STATUS' => ForgottenBulkJobTable::STATUS_RUNNING,
				'CREATED' => $now,
				'MODIFIED' => $now,
			]);
		}
		finally
		{
			$connection->unlock($lockName);
		}

		if (!$addResult->isSuccess())
		{
			return $result->addErrors($addResult->getErrors());
		}

		$jobId = (int)$addResult->getId();
		ForgottenBulkActionStepper::bindJob($jobId);

		return $result->setData(['jobId' => $jobId]);
	}

	/**
	 * The outcome of a job of the initiator.
	 *
	 * @return array{status: string, total: int, processed: int, failed: int}|null null for a job that is missing
	 *     or is not the initiator's
	 */
	public function getResult(int $jobId): ?array
	{
		$row = self::readJob($jobId);
		if (!$row || (int)$row['USER_ID'] !== $this->userId)
		{
			return null;
		}

		$items = self::items($row);
		$outcomes = array_count_values($items);

		return [
			'status' => (string)$row['STATUS'],
			'total' => count($items),
			'processed' => (int)($outcomes[ForgottenBulkJobTable::ITEM_PROCESSED] ?? 0),
			'failed' => (int)($outcomes[ForgottenBulkJobTable::ITEM_FAILED] ?? 0),
		];
	}

	/**
	 * One background step of a job of the initiator: portions of the pending processes one after another while
	 * the budget of the step lasts.
	 *
	 * @return bool whether pending processes are left for the next step
	 */
	public function runStep(int $jobId): bool
	{
		$row = self::readJob($jobId);
		if (
			!$row
			|| (int)$row['USER_ID'] !== $this->userId
			|| $row['STATUS'] !== ForgottenBulkJobTable::STATUS_RUNNING
		)
		{
			return false;
		}

		$templateId = (int)$row['TEMPLATE_ID'];
		$operation = (string)$row['OPERATION'];
		$toUserId = (int)$row['TO_USER_ID'];
		$items = self::items($row);
		$budget = self::positiveOption(self::STEP_SECONDS_OPTION, self::DEFAULT_STEP_SECONDS);
		$batchSize = self::positiveOption(self::BATCH_SIZE_OPTION, self::DEFAULT_BATCH_SIZE);
		$startedAt = microtime(true);

		while (($pending = array_keys($items, ForgottenBulkJobTable::ITEM_PENDING, true)) !== [])
		{
			// the budget is checked before a portion, so the step overruns it by the last portion at most
			if (microtime(true) - $startedAt >= $budget)
			{
				return true;
			}

			if (!$this->mayGoOn($templateId, $operation, $toUserId))
			{
				foreach ($pending as $workflowId)
				{
					$items[$workflowId] = ForgottenBulkJobTable::ITEM_FAILED;
				}

				break;
			}

			$portion = array_map('strval', array_slice($pending, 0, $batchSize));
			$forgotten = array_fill_keys($this->counter->filterForgottenWorkflowIds($templateId, $portion), true);

			$dropped = array_diff($portion, array_keys($forgotten));
			if ($dropped !== [])
			{
				foreach ($dropped as $workflowId)
				{
					$items[$workflowId] = ForgottenBulkJobTable::ITEM_FAILED;
				}
				$this->writeItems($jobId, $items);
			}

			foreach ($portion as $workflowId)
			{
				if (!isset($forgotten[$workflowId]))
				{
					continue;
				}

				$items[$workflowId] = $this->handle($workflowId, $operation, $toUserId)
					? ForgottenBulkJobTable::ITEM_PROCESSED
					: ForgottenBulkJobTable::ITEM_FAILED
				;
				// written at once: a step repeated after a crash takes the pending ones only
				$this->writeItems($jobId, $items);
			}
		}

		$this->writeItems($jobId, $items, ForgottenBulkJobTable::STATUS_DONE);

		return false;
	}

	/**
	 * The checks of the start that may have gone stale since: the flag, the account and the rights of the
	 * initiator, the area of the template and the employee.
	 */
	private function mayGoOn(int $templateId, string $operation, int $toUserId): bool
	{
		if (
			Feature::isDisabled(AutomationHealthFlag::class)
			|| !self::isActiveUser($this->userId)
			|| !$this->isAllowed()
		)
		{
			return false;
		}

		if ($this->scope->filterTemplateIds([$templateId]) === [])
		{
			return false;
		}

		return $operation !== ForgottenBulkJobTable::OPERATION_DELEGATE || self::isAllowedTarget($toUserId);
	}

	/** @return bool whether the process is handled */
	private function handle(string $workflowId, string $operation, int $toUserId): bool
	{
		try
		{
			if ($operation === ForgottenBulkJobTable::OPERATION_STOP)
			{
				/** @var TerminateWorkflowCommandResult $result */
				$result = (new TerminateWorkflowCommand($workflowId, authorizedByCaller: true))->run();

				return $result->terminatedCount === 1;
			}

			if ($operation === ForgottenBulkJobTable::OPERATION_DELEGATE)
			{
				/** @var ReplaceWorkflowTaskUsersCommandResult $result */
				$result = (new ReplaceWorkflowTaskUsersCommand($workflowId, $toUserId, $this->userId, true))->run();

				return $result->isWorkflowHandled();
			}
		}
		catch (\Throwable $exception)
		{
			// the failure of one process spoils its own outcome and nothing else; one record per step is
			// enough for the shared log of the exception handler, as at TerminateWorkflowCommandHandler
			if (!$this->isFailureLogged)
			{
				Application::getInstance()->getExceptionHandler()->writeToLog(
					$exception,
					ExceptionHandlerLog::CAUGHT_EXCEPTION,
				);
				$this->isFailureLogged = true;
			}
		}

		return false;
	}

	/** @param array<string, string> $items */
	private function writeItems(int $jobId, array $items, ?string $status = null): void
	{
		$fields = [
			'ITEMS' => $items,
			'MODIFIED' => new DateTime(),
		];
		if ($status !== null)
		{
			$fields['STATUS'] = $status;
		}

		ForgottenBulkJobTable::update($jobId, $fields);
	}

	private static function isActiveUser(int $userId): bool
	{
		if ($userId <= 0)
		{
			return false;
		}

		$row = UserTable::query()
			->setSelect(['ID'])
			->where('ID', $userId)
			->where('ACTIVE', 'Y')
			->setLimit(1)
			->fetch()
		;

		return (bool)$row;
	}

	/** An option of the module; a value that is not a positive number falls back to the default. */
	private static function positiveOption(string $name, int $default): int
	{
		$value = (int)Option::get(self::MODULE_ID, $name, (string)$default);

		return $value > 0 ? $value : $default;
	}

	/**
	 * @return list<string>|null the IDs without repeats; null when an item is no ID of a process
	 */
	private static function normalizeWorkflowIds(array $workflowIds): ?array
	{
		$ids = [];
		foreach ($workflowIds as $workflowId)
		{
			if (!is_string($workflowId) || !preg_match(self::WORKFLOW_ID_PATTERN, $workflowId))
			{
				return null;
			}

			$ids[$workflowId] = true;
		}

		return array_map('strval', array_keys($ids));
	}

	private static function isOperation(string $operation): bool
	{
		return in_array(
			$operation,
			[ForgottenBulkJobTable::OPERATION_STOP, ForgottenBulkJobTable::OPERATION_DELEGATE],
			true,
		);
	}

	private function hasRunningJob(): bool
	{
		$row = ForgottenBulkJobTable::query()
			->setSelect(['ID'])
			->where('USER_ID', $this->userId)
			->where('STATUS', ForgottenBulkJobTable::STATUS_RUNNING)
			->where('MODIFIED', '>', DateTime::createFromTimestamp(time() - self::BUSY_SECONDS))
			->setLimit(1)
			->fetch()
		;

		return (bool)$row;
	}

	private static function readJob(int $jobId): ?array
	{
		if ($jobId <= 0)
		{
			return null;
		}

		$row = ForgottenBulkJobTable::getById($jobId)->fetch();

		return $row ?: null;
	}

	/**
	 * @return array<string, string> workflow ID => its outcome, in the order of the selection
	 */
	private static function items(array $row): array
	{
		$items = [];
		foreach ((array)($row['ITEMS'] ?? []) as $workflowId => $outcome)
		{
			$items[(string)$workflowId] = (string)$outcome;
		}

		return $items;
	}
}
