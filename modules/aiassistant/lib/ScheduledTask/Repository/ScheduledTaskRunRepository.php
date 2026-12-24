<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\ScheduledTask\Repository;

use Bitrix\AiAssistant\Core\Dto\SessionOriginDto;
use Bitrix\AiAssistant\Core\Model\MartaSessionTable;
use Bitrix\AiAssistant\Core\Repository\SessionRepository;
use Bitrix\AiAssistant\ScheduledTask\Enum\RunStatus;
use Bitrix\AiAssistant\ScheduledTask\Model\ScheduledTaskRunTable;
use Bitrix\Main\ORM\Data\AddResult;
use Bitrix\Main\ORM\Query\Query;
use Bitrix\Main\Type\DateTime;

class ScheduledTaskRunRepository
{
	public const DEFAULT_BATCH_SIZE = 100;

	private ConditionalUpdater $conditionalUpdater;

	public function __construct(?ConditionalUpdater $conditionalUpdater = null)
	{
		$this->conditionalUpdater = $conditionalUpdater ?? new ConditionalUpdater();
	}

	public function create(
		int $taskId,
		int $taskVersion,
		DateTime $scheduledAt,
		?DateTime $availableAt = null,
	): AddResult
	{
		$now = new DateTime();
		$fields = [
			'TASK_ID' => $taskId,
			'TASK_VERSION' => $taskVersion,
			'SCHEDULED_AT' => $scheduledAt,
			// Born queued inside the materialization transaction: a run that exists but is not
			// picked up by any status is unrecoverable, so there is no separate "new" state.
			'STATUS' => RunStatus::Queued->value,
			'ATTEMPT' => 0,
			'CREATED_AT' => $now,
			'UPDATED_AT' => $now,
		];
		if ($availableAt !== null)
		{
			$fields['AVAILABLE_AT'] = $availableAt;
		}

		return ScheduledTaskRunTable::add($fields);
	}

	public function findById(int $runId): ?array
	{
		$row = ScheduledTaskRunTable::query()
			->setSelect(['*'])
			->where('ID', $runId)
			->setLimit(1)
			->fetch()
		;

		return $row === false ? null : $row;
	}

	public function findByContextId(string $contextId): ?array
	{
		if ($contextId === '')
		{
			return null;
		}

		$row = ScheduledTaskRunTable::query()
			->setSelect(['*'])
			->where('CONTEXT_ID', $contextId)
			->setLimit(1)
			->fetch()
		;

		return $row === false ? null : $row;
	}

	/**
	 * LAST_SUCCESS_AT of a task is the FINISHED_AT of the run that stored it.
	 */
	public function findSucceededIdByFinishedAt(int $taskId, DateTime $finishedAt): ?int
	{
		$row = ScheduledTaskRunTable::query()
			->setSelect(['ID'])
			->where('TASK_ID', $taskId)
			->where('STATUS', RunStatus::Succeeded->value)
			->where('FINISHED_AT', $finishedAt)
			->setOrder(['ID' => 'DESC'])
			->setLimit(1)
			->fetch()
		;

		return $row === false ? null : (int)$row['ID'];
	}

	/**
	 * @return array<int, array>
	 */
	public function findLatestByTaskIds(array $taskIds): array
	{
		$taskIds = array_values(array_unique(array_filter(
			array_map('intval', $taskIds),
			static fn(int $taskId): bool => $taskId > 0,
		)));
		if ($taskIds === [])
		{
			return [];
		}

		$latestIds = array_column(
			ScheduledTaskRunTable::query()
				->setSelect([
					'TASK_ID',
					'MAX_ID' => Query::expr()->max('ID'),
				])
				->whereIn('TASK_ID', $taskIds)
				->setGroup(['TASK_ID'])
				->fetchAll(),
			'MAX_ID',
		);
		if ($latestIds === [])
		{
			return [];
		}

		$result = [];
		foreach (
			ScheduledTaskRunTable::query()
				->setSelect([
					'ID',
					'TASK_ID',
					'STATUS',
					'SCHEDULED_AT',
					'STARTED_AT',
					'FINISHED_AT',
					'ERROR_CODE',
					'ERROR_MESSAGE',
				])
				->whereIn('ID', array_map('intval', $latestIds))
				->fetchAll()
			as $run
		)
		{
			$result[(int)$run['TASK_ID']] = $run;
		}

		return $result;
	}

	/**
	 * @param RunStatus[] $statuses
	 */
	public function findForRecovery(
		array $statuses,
		DateTime $availableAt,
		DateTime $updatedBefore,
		int $limit = self::DEFAULT_BATCH_SIZE,
	): array
	{
		$statuses = array_map(static fn(RunStatus $status): string => $status->value, $statuses);
		if ($statuses === [] || $limit < 1)
		{
			return [];
		}

		$availabilityFilter = Query::filter()
			->logic('or')
			->whereNull('AVAILABLE_AT')
			->where('AVAILABLE_AT', '<=', $availableAt)
		;

		// The order matches IX_AI_CRON_RUN_STALE (STATUS, UPDATED_AT, ID), while the optimizer
		// may still prefer IX_AI_CRON_RUN_RECOVERY when AVAILABLE_AT is more selective.
		$query = ScheduledTaskRunTable::query()
			->setSelect(['ID', 'ATTEMPT'])
			->whereIn('STATUS', $statuses)
			->where($availabilityFilter)
			->setOrder([
				'UPDATED_AT' => 'ASC',
				'ID' => 'ASC',
			])
			->setLimit($limit)
		;
		if ($statuses === [RunStatus::WaitingCallback->value])
		{
			return $this->findCallbackTimeouts($query, $availableAt, $updatedBefore);
		}
		$query->where('UPDATED_AT', '<=', $updatedBefore);

		return $query->fetchAll();
	}

	private function findCallbackTimeouts(Query $query, DateTime $now, DateTime $updatedBefore): array
	{
		$candidates = $query
			->setSelect(['ID', 'ATTEMPT', 'CONTEXT_ID', 'AVAILABLE_AT', 'STARTED_AT', 'UPDATED_AT'])
			->setOrder(['AVAILABLE_AT' => 'ASC', 'UPDATED_AT' => 'ASC', 'ID' => 'ASC'])
			->fetchAll()
		;
		$contextIds = array_values(array_filter(array_column($candidates, 'CONTEXT_ID')));
		$sessions = $contextIds === [] ? [] : MartaSessionTable::query()
			->setSelect(['CONTEXT_ID', 'EXPIRES_AT'])
			->whereIn('CONTEXT_ID', $contextIds)
			->fetchAll()
		;
		$deadlines = array_column($sessions, 'EXPIRES_AT', 'CONTEXT_ID');
		$fallbackSeconds = $now->getTimestamp() - $updatedBefore->getTimestamp();
		$result = [];
		foreach ($candidates as $run)
		{
			$storedDeadline = $run['AVAILABLE_AT'];
			$startedAt = $run['STARTED_AT'] ?? $run['UPDATED_AT'];
			// Legacy queue/retry times precede execution; a session deadline follows its start.
			if ($storedDeadline === null || $storedDeadline->getTimestamp() <= $startedAt->getTimestamp())
			{
				$storedDeadline = DateTime::createFromTimestamp($run['UPDATED_AT']->getTimestamp() + $fallbackSeconds);
			}
			$deadline = $deadlines[$run['CONTEXT_ID']] ?? $storedDeadline;
			if ($deadline->getTimestamp() > $now->getTimestamp())
			{
				// Backfill legacy runs, or defer a renewed session, without moving UPDATED_AT.
				$filter = Query::filter()
					->where('ID', $run['ID'])
					->where('STATUS', RunStatus::WaitingCallback->value)
					->where('UPDATED_AT', $run['UPDATED_AT'])
				;
				if ($run['AVAILABLE_AT'] === null)
				{
					$filter->whereNull('AVAILABLE_AT');
				}
				else
				{
					$filter->where('AVAILABLE_AT', $run['AVAILABLE_AT']);
				}
				$this->conditionalUpdater->update(ScheduledTaskRunTable::class, $filter, ['AVAILABLE_AT' => $deadline]);

				continue;
			}
			$result[] = ['ID' => $run['ID'], 'ATTEMPT' => $run['ATTEMPT']];
		}

		return $result;
	}

	public function transitionStatus(
		int $runId,
		RunStatus $from,
		RunStatus $to,
		array $fields = [],
	): bool
	{
		$fields = array_intersect_key(
			$fields,
			array_fill_keys([
				'ATTEMPT',
				'AVAILABLE_AT',
				'CONTEXT_ID',
				'PENDING_MESSAGE_ID',
				'CALLBACK_PAYLOAD',
				'ERROR_CODE',
				'ERROR_MESSAGE',
				'STARTED_AT',
				'FINISHED_AT',
			], true),
		);
		$fields['STATUS'] = $to->value;
		$fields['UPDATED_AT'] = new DateTime();
		if ($to === RunStatus::WaitingCallback)
		{
			$sessionQuery = MartaSessionTable::query()->setSelect(['EXPIRES_AT'])->setLimit(1);
			if (!empty($fields['CONTEXT_ID']))
			{
				$sessionQuery->where('CONTEXT_ID', $fields['CONTEXT_ID']);
			}
			else
			{
				$sessionQuery
					->where('ORIGIN_TYPE', SessionOriginDto::TYPE_SCHEDULED_TASK)
					->where('ORIGIN_ID', $runId)
				;
			}
			$session = $sessionQuery->fetch();
			$fields['AVAILABLE_AT'] = $session['EXPIRES_AT'] ?? DateTime::createFromTimestamp(
				$fields['UPDATED_AT']->getTimestamp() + SessionRepository::getExpirationMinutes() * 60,
			);
		}

		return $this->conditionalUpdater->update(
			ScheduledTaskRunTable::class,
			Query::filter()
				->where('ID', $runId)
				->where('STATUS', $from->value),
			$fields,
		);
	}

	public function claimQueuedForRecovery(
		int $runId,
		DateTime $updatedBefore,
		DateTime $claimedAt,
	): bool
	{
		return $this->conditionalUpdater->update(
			ScheduledTaskRunTable::class,
			Query::filter()
				->where('ID', $runId)
				->where('STATUS', RunStatus::Queued->value)
				->where('UPDATED_AT', '<=', $updatedBefore),
			[
				'UPDATED_AT' => clone $claimedAt,
			],
		);
	}

	public function findTerminalForCleanup(
		DateTime $updatedBefore,
		int $limit = self::DEFAULT_BATCH_SIZE,
	): array
	{
		if ($limit < 1)
		{
			return [];
		}

		return ScheduledTaskRunTable::query()
			->setSelect(['ID', 'TASK_ID'])
			->whereIn('STATUS', [
				RunStatus::Succeeded->value,
				RunStatus::Failed->value,
				RunStatus::Skipped->value,
			])
			->where('UPDATED_AT', '<=', $updatedBefore)
			->setOrder(['UPDATED_AT' => 'ASC', 'ID' => 'ASC'])
			->setLimit($limit)
			->fetchAll()
		;
	}

	public function deleteTerminalForCleanup(array $runIds, DateTime $updatedBefore): int
	{
		$runIds = array_values(array_unique(array_filter(
			array_map('intval', $runIds),
			static fn(int $runId): bool => $runId > 0,
		)));
		if ($runIds === [])
		{
			return 0;
		}

		ScheduledTaskRunTable::deleteByFilter(
			Query::filter()
				->whereIn('ID', $runIds)
				->whereIn('STATUS', [
					RunStatus::Succeeded->value,
					RunStatus::Failed->value,
					RunStatus::Skipped->value,
				])
				->where('UPDATED_AT', '<=', $updatedBefore),
		);

		return (int)ScheduledTaskRunTable::getEntity()->getConnection()->getAffectedRowsCount();
	}
}
