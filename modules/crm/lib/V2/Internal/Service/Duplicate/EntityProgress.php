<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Duplicate;

use Bitrix\Crm\V2\Internal\Entity\Duplicate\RunIterationState;
use Bitrix\Crm\V2\Internal\Entity\Duplicate\RunPhase;
use Bitrix\Crm\V2\Internal\Entity\Duplicate\RunStatus;
use Bitrix\Crm\V2\Internal\Model\Duplicate\SearchRunTable;
use Bitrix\Crm\V2\Internal\Repository\Duplicate\ExclusionRepository;
use Bitrix\Crm\V2\Internal\Repository\Duplicate\SearchBucketRepository;
use Bitrix\Crm\V2\Internal\Repository\Duplicate\SearchEntityProgressRepository;
use Bitrix\Crm\V2\Internal\Repository\Duplicate\SearchGroupRepository;
use Bitrix\Crm\V2\Internal\Repository\Duplicate\SearchRunRepository;
use Bitrix\Main\Application;
use Bitrix\Main\Type\DateTime;

final class EntityProgress
{
	public function __construct(
		private readonly SearchEntityProgressRepository $entities = new SearchEntityProgressRepository(),
		private readonly SearchRunRepository $runs = new SearchRunRepository(),
		private readonly SearchGroupRepository $groups = new SearchGroupRepository(),
		private readonly ExclusionRepository $exclusions = new ExclusionRepository(),
	)
	{
	}

	public static function processedEntities(array $run): ?int
	{
		$state = RunIterationState::fromJson($run['AUTO_MERGE_PICK_STATE'] ?? null);
		if ($state->unresolvedEntities === null)
		{
			return null;
		}

		$total = max(0, (int)($run['TOTAL_ENTITIES'] ?? 0));

		return max(0, $total - min($total, $state->unresolvedEntities));
	}

	public function initializePage(array $run, int $limit = SearchEntityProgressRepository::PAGE_SIZE): array
	{
		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		$connection = Application::getConnection();
		$level = new \ReflectionProperty($connection, 'transactionLevel');
		try
		{
			if ((int)$level->getValue($connection) !== 0)
			{
				throw new \LogicException('Entity progress initialization requires its own transaction');
			}
			$connection->startTransaction();
			try
			{
				$runId = (int)$run['ID'];
				$table = $connection->getSqlHelper()->quote(SearchRunTable::getTableName());
				$connection->query("SELECT ID FROM {$table} WHERE ID = {$runId} FOR UPDATE")->fetch();
				$run = $this->runs->getById($runId);
				if ($run === null)
				{
					throw new \RuntimeException('Duplicate search run no longer exists');
				}
				$state = RunIterationState::fromJson($run['AUTO_MERGE_PICK_STATE'] ?? null);
				if ($run['STATUS'] !== RunStatus::Running->value || $run['PHASE'] !== RunPhase::Keys->value
					|| !in_array($state->stage, [RunIterationState::STAGE_SEARCH, RunIterationState::STAGE_PROGRESS_INIT], true))
				{
					$connection->commitTransaction();

					return $run;
				}
				if ($state->stage === RunIterationState::STAGE_SEARCH)
				{
					$state->stage = RunIterationState::STAGE_PROGRESS_INIT;
					$state->progressInitCursor = 0;
					$state->progressInitPendingEntities = 0;
				}
				$limit = max(1, min(SearchEntityProgressRepository::PAGE_SIZE, $limit));
				$ids = $this->entities->getEntityIdsPage($runId, $state->progressInitCursor, $limit);
				$pending = $this->entities->getStates($runId, $ids);
				$excluded = $this->exclusions->findExcluded((int)$run['ENTITY_TYPE_ID'], $ids);
				$state->progressInitPendingEntities += count(array_diff_key($pending, $excluded));
				if ($ids !== [])
				{
					$state->progressInitCursor = $ids[array_key_last($ids)];
				}
				$more = count($ids) === $limit
					&& $this->entities->getEntityIdsPage($runId, $state->progressInitCursor, 1) !== [];
				$fields = ['UPDATED_AT' => new DateTime()];
				if (!$more)
				{
					$state->unresolvedEntities = $state->progressInitPendingEntities;
					$state->stage = RunIterationState::STAGE_SEARCH;
					$fields += [
						'PHASE' => RunPhase::Groups->value,
						'CURSOR_ID' => 0,
						'CURSOR_KEY' => '',
						'PROCESSED_ITEMS' => 0,
						'TOTAL_ITEMS' => (new SearchBucketRepository())->countBuckets($runId),
					];
				}
				$fields['AUTO_MERGE_PICK_STATE'] = $state->toJson();
				$this->runs->updateFields($runId, $fields);
				$connection->commitTransaction();

				return $this->runs->getById($runId);
			}
			catch (\Throwable $exception)
			{
				if ((int)$level->getValue($connection) > 0)
				{
					$connection->rollbackTransaction();
				}
				else
				{
					$connection->queryExecute('ROLLBACK');
				}
				throw $exception;
			}
		}
		finally
		{
			$pool->useMasterOnly(false);
		}
	}

	public function completedAfterBucket(
		array $run,
		array $entityIds,
		string $cursor,
		?GroupBatchContext $context = null,
	): int
	{
		return $this->countCompletedAfter($run, $entityIds, $cursor, $context, true);
	}

	public function completedAfterBuckets(
		array $run,
		array $entityIds,
		string $cursor,
		?GroupBatchContext $context = null,
	): int
	{
		return $this->countCompletedAfter($run, $entityIds, $cursor, $context, false);
	}

	private function countCompletedAfter(
		array $run,
		array $entityIds,
		string $cursor,
		?GroupBatchContext $context,
		bool $requireCurrent,
	): int
	{
		$completed = 0;
		foreach (array_chunk(array_values(array_unique($entityIds)), SearchEntityProgressRepository::PAGE_SIZE) as $ids)
		{
			$states = $this->entities->getStates((int)$run['ID'], $ids, $cursor, (string)$run['CURSOR_KEY']);
			$excluded = $context?->excluded()
				?? $this->exclusions->findExcluded((int)$run['ENTITY_TYPE_ID'], $ids);
			$groups = ($run['AUTO_MERGE'] ?? 'N') === 'Y'
				? ($context?->groupIds() ?? $this->groups->findGroupIds((int)$run['ID'], $ids))
				: [];
			foreach ($states as $id => $state)
			{
				if ((!$requireCurrent || $state['current']) && !$state['later'] && !$state['incomplete']
					&& $state['afterCheckpoint']
					&& !isset($excluded[$id]) && !isset($groups[$id]))
				{
					++$completed;
				}
			}
		}

		return $completed;
	}

	public function completedAfterGroup(array $run, array $entityIds, array $liveIds): int
	{
		$completed = 0;
		$live = array_fill_keys($liveIds, true);
		foreach (array_chunk(array_values(array_unique($entityIds)), SearchEntityProgressRepository::PAGE_SIZE) as $ids)
		{
			$states = $this->entities->getStates((int)$run['ID'], $ids, (string)$run['CURSOR_KEY']);
			$excluded = $this->exclusions->findExcluded((int)$run['ENTITY_TYPE_ID'], $ids);
			foreach ($states as $id => $state)
			{
				if (!isset($excluded[$id]) && (!isset($live[$id]) || (!$state['incomplete'] && !$state['later'])))
				{
					++$completed;
				}
			}
		}

		return $completed;
	}
}
