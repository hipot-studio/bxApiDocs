<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Duplicate;

use Bitrix\Crm\Field;
use Bitrix\Crm\Item;
use Bitrix\Crm\Merger\ConflictResolutionMode;
use Bitrix\Crm\Merger\DealMergerException;
use Bitrix\Crm\Merger\EntityMergerException;
use Bitrix\Crm\Merger\EntityMergerFactory;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\Service\Context;
use Bitrix\Crm\Service\Factory;
use Bitrix\Crm\Service\UserPermissions;
use Bitrix\Crm\UserField\Visibility\VisibilityManager;
use Bitrix\Crm\V2\Internal\Entity\Duplicate\RunIterationState;
use Bitrix\Crm\V2\Internal\Repository\Duplicate\SearchGroupRepository;
use Bitrix\Crm\V2\Internal\Repository\Duplicate\SearchRunRepository;
use Bitrix\Main\Application;
use Bitrix\Main\DI\ServiceLocator;

/** Advances automatic merging of the completed groups of one search run. */
final class AutoMergeGroups
{
	private const MERGE_PARTICIPANT_LIMIT = 50;
	private const READ_CHUNK_SIZE = 500;
	private const FINALIZING_SCAN_CURSOR = -2;

	public function __construct(
		private readonly SearchRunRepository $runs = new SearchRunRepository(),
		private readonly SearchGroupRepository $groups = new SearchGroupRepository(),
		private readonly SuccessorPicker $successors = new SuccessorPicker(),
		private readonly EntityProgress $entityProgress = new EntityProgress(),
	)
	{
	}

	/** Returns true once every remaining group has been processed. */
	public function processNext(array $run): bool
	{
		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			return $this->processNextFromMaster($run);
		}
		finally
		{
			$pool->useMasterOnly(false);
		}
	}

	private function processNextFromMaster(array $run): bool
	{
		$runId = (int)$run['ID'];
		$entityTypeId = (int)$run['ENTITY_TYPE_ID'];
		$userId = (int)$run['USER_ID'];
		$groupId = (int)$run['AUTO_MERGE_GROUP_ID'];
		$groupCursor = (int)$run['AUTO_MERGE_GROUP_CURSOR'];

		if ($groupId === 0)
		{
			$groupPage = $this->groups->getGroupsPageById($runId, 1, $groupCursor);
			if ($groupPage === [])
			{
				return true;
			}

			$groupId = (int)$groupPage[0]['GROUP_ID'];
			$this->runs->advanceProgress($runId, [
				'AUTO_MERGE_GROUP_ID' => $groupId,
				'AUTO_MERGE_ENTITY_CURSOR' => 0,
				'AUTO_MERGE_ENTITY_SCAN_CURSOR' => 0,
				'AUTO_MERGE_VERIFY_CURSOR' => 0,
			]);
			$run['AUTO_MERGE_GROUP_ID'] = $groupId;
			$run['AUTO_MERGE_ENTITY_CURSOR'] = 0;
			$run['AUTO_MERGE_ENTITY_SCAN_CURSOR'] = 0;
			$run['AUTO_MERGE_VERIFY_CURSOR'] = 0;
		}

		if ((int)$run['AUTO_MERGE_ENTITY_SCAN_CURSOR'] === self::FINALIZING_SCAN_CURSOR)
		{
			$this->finishGroup($runId, $groupId);

			return false;
		}
		$survivorId = (int)$run['AUTO_MERGE_SURVIVOR_ID'];
		if ($survivorId === 0)
		{
			$cursor = (int)$run['AUTO_MERGE_ENTITY_CURSOR'];
			$entityIds = $this->groups->getGroupEntityIdsPage(
				$runId,
				$groupId,
				$cursor,
				self::READ_CHUNK_SIZE,
			);
			$fullnessFields = $this->fullnessFieldIds($entityTypeId, $userId);
			$items = $this->readGroupItemsPage($entityIds, $entityTypeId, $userId);
			$pickState = $this->getIterationState($runId)->getPick();
			$pickState = $this->successors->advanceCandidates(
				$entityTypeId,
				$items,
				$fullnessFields,
				$pickState,
				(new FullnessReader())->readVisible(
					Container::getInstance()->getFactory($entityTypeId),
					$items,
					$fullnessFields,
					$userId,
				),
			);
			if (count($entityIds) === self::READ_CHUNK_SIZE)
			{
				$this->runs->advanceProgress($runId, [
					'AUTO_MERGE_ENTITY_CURSOR' => $entityIds[array_key_last($entityIds)],
					'AUTO_MERGE_PICK_STATE' => $this->encodePickState($runId, $pickState),
				]);

				return false;
			}

			$successor = $this->successors->successorFromCandidates($pickState);
			if ($successor === null)
			{
				$this->finishGroup($runId, $groupId);

				return false;
			}

			$survivorId = $successor->entityId;
			$this->runs->advanceProgress($runId, [
				'AUTO_MERGE_SURVIVOR_ID' => $survivorId,
				'AUTO_MERGE_ENTITY_CURSOR' => 0,
				'AUTO_MERGE_ENTITY_SCAN_CURSOR' => 0,
				'AUTO_MERGE_PICK_STATE' => $this->encodePickState($runId, null),
			]);

			return false;
		}

		$scanCursor = (int)($run['AUTO_MERGE_ENTITY_SCAN_CURSOR'] ?? 0);
		if ($scanCursor === -1)
		{
			return $this->verifyMergedGroupPage($runId, $groupId, $survivorId, $entityTypeId, $run);
		}

		$cursor = (int)$run['AUTO_MERGE_ENTITY_CURSOR'];
		$donors = [];
		$nextCursor = $cursor;
		$factory = Container::getInstance()->getFactory($entityTypeId);
		if ($factory === null)
		{
			throw new \RuntimeException('No CRM factory for entity type ' . $entityTypeId);
		}

		$rows = $this->groups->getGroupItems($runId, $groupId, $scanCursor, self::READ_CHUNK_SIZE);
		if ($rows === [])
		{
			$this->runs->advanceProgress($runId, ['AUTO_MERGE_ENTITY_SCAN_CURSOR' => -1]);

			return false;
		}

		$ids = array_map(static fn(array $row): int => (int)$row['ENTITY_ID'], $rows);
		$scanCursor = $ids[array_key_last($ids)];
		$liveItems = $factory->getItemsFilteredByPermissions(
				[
					'select' => [Item::FIELD_NAME_ID],
					'filter' => ['@' . Item::FIELD_NAME_ID => $ids],
				],
				$userId,
				UserPermissions::OPERATION_READ,
			);
		$liveIds = [];
		foreach ($liveItems as $item)
		{
			$liveIds[$item->getId()] = true;
		}
		$iteration = $this->getIterationState($runId);
		if ($iteration->pendingDonorIds !== null)
		{
			foreach ($iteration->pendingDonorIds as $pendingDonorId)
			{
				if (!isset($liveIds[$pendingDonorId]))
				{
					$iteration->mergeSucceeded = true;
					break;
				}
			}
			$iteration->pendingDonorIds = null;
			$this->runs->advanceProgress($runId, ['AUTO_MERGE_PICK_STATE' => $iteration->toJson()]);
		}

		foreach ($ids as $id)
		{
			if ($id === $survivorId || !isset($liveIds[$id]))
			{
				continue;
			}

			$donors[] = $id;
			$nextCursor = $id;
			if (count($donors) === self::MERGE_PARTICIPANT_LIMIT - 1)
			{
				break;
			}
		}

		if ($donors === [])
		{
			$this->runs->advanceProgress($runId, ['AUTO_MERGE_ENTITY_SCAN_CURSOR' => $scanCursor]);

			return false;
		}

		if ($this->hasCategoryConflict($factory, $donors, $survivorId, $userId))
		{
			$this->finishGroup($runId, $groupId);

			return false;
		}

		$locator = ServiceLocator::getInstance();
		$iteration->pendingDonorIds = $donors;
		$this->runs->advanceProgress($runId, ['AUTO_MERGE_PICK_STATE' => $iteration->toJson()]);
		$previousContext = Container::getInstance()->getContext();
		$context = (new Context())->setUserId($userId)->setScope(Context::SCOPE_TASK);
		$locator->addInstance('crm.service.context', $context);
		try
		{
			$merger = EntityMergerFactory::create($entityTypeId, $userId, true);
			$merger->setConflictResolutionMode(ConflictResolutionMode::ASK_USER);
			$merger->setIsAutomatic(true);
			$merger->mergeBatch($donors, $survivorId);
		}
		catch (EntityMergerException $exception)
		{
			if (!in_array($exception->getCode(), [
				EntityMergerException::CONFLICT_OCCURRED,
				EntityMergerException::CONFLICT_RESOLUTION_NOT_SUPPORTED,
				EntityMergerException::READ_DENIED,
				EntityMergerException::UPDATE_DENIED,
				EntityMergerException::DELETE_DENIED,
				EntityMergerException::NOT_FOUND,
				DealMergerException::CONFLICT_OCCURRED_CATEGORY,
				DealMergerException::CONFLICT_OCCURRED_RECURRENCE,
			], true))
			{
				throw $exception;
			}

			$remainingDonors = $factory->getItemsFilteredByPermissions(
				[
					'select' => [Item::FIELD_NAME_ID],
					'filter' => ['@' . Item::FIELD_NAME_ID => $donors],
				],
				$userId,
				UserPermissions::OPERATION_READ,
			);
			if (count($remainingDonors) < count($donors))
			{
				$iteration->mergeSucceeded = true;
			}
			$iteration->pendingDonorIds = null;
			$this->runs->advanceProgress($runId, ['AUTO_MERGE_PICK_STATE' => $iteration->toJson()]);

			$this->finishGroup($runId, $groupId);

			return false;
		}
		finally
		{
			$locator->addInstance('crm.service.context', $previousContext);
		}

		$nextScanCursor = count($donors) === self::MERGE_PARTICIPANT_LIMIT - 1
			? $nextCursor
			: $scanCursor;
		$iteration->mergeSucceeded = true;
		$iteration->pendingDonorIds = null;
		$this->runs->advanceProgress($runId, [
			'AUTO_MERGE_ENTITY_CURSOR' => $nextCursor,
			'AUTO_MERGE_ENTITY_SCAN_CURSOR' => $nextScanCursor,
			'AUTO_MERGE_PICK_STATE' => $iteration->toJson(),
		]);

		return false;
	}

	private function hasCategoryConflict(Factory $factory, array $donors, int $survivorId, int $userId): bool
	{
		if (!$factory->isCategoriesSupported())
		{
			return false;
		}

		$items = $factory->getItemsFilteredByPermissions(
			[
				'select' => [Item::FIELD_NAME_ID, Item::FIELD_NAME_CATEGORY_ID],
				'filter' => ['@' . Item::FIELD_NAME_ID => array_merge($donors, [$survivorId])],
			],
			$userId,
			UserPermissions::OPERATION_READ,
		);
		$categoryIds = [];
		foreach ($items as $item)
		{
			$categoryIds[$item->getId()] = $item->getCategoryId();
		}

		if (!isset($categoryIds[$survivorId]))
		{
			return false;
		}

		foreach ($categoryIds as $categoryId)
		{
			if ($categoryId !== null && $categoryId !== $categoryIds[$survivorId])
			{
				return true;
			}
		}

		return false;
	}

	/** @param int[] $entityIds @return array<int, Item> */
	private function readGroupItemsPage(
		array $entityIds,
		int $entityTypeId,
		int $userId,
	): array
	{
		if ($entityIds === [])
		{
			return [];
		}

		$factory = Container::getInstance()->getFactory($entityTypeId);
		if ($factory === null)
		{
			throw new \RuntimeException('No CRM factory for entity type ' . $entityTypeId);
		}

		$select = [Item::FIELD_NAME_ID, Item::FIELD_NAME_CREATED_TIME, Item::FIELD_NAME_UPDATED_TIME];
		if ($factory->isCategoriesSupported())
		{
			$select[] = Item::FIELD_NAME_CATEGORY_ID;
		}
		$readableItems = $factory->getItemsFilteredByPermissions(
			[
				'select' => $select,
				'filter' => ['@' . Item::FIELD_NAME_ID => $entityIds],
			],
			$userId,
			UserPermissions::OPERATION_READ,
		);
		$items = [];
		foreach ($readableItems as $item)
		{
			$items[$item->getId()] = $item;
		}

		return $items;
	}

	private function getIterationState(int $runId): RunIterationState
	{
		$run = $this->runs->getById($runId);

		return RunIterationState::fromJson($run['AUTO_MERGE_PICK_STATE'] ?? null);
	}

	private function encodePickState(int $runId, ?array $pickState): string
	{
		$state = $this->getIterationState($runId);
		$state->setPick($pickState);

		return $state->toJson();
	}

	/** @return string[] */
	private function fullnessFieldIds(int $entityTypeId, int $userId): array
	{
		$factory = Container::getInstance()->getFactory($entityTypeId);
		if ($factory === null)
		{
			return [];
		}

		$inaccessibleFields = VisibilityManager::getNotAccessibleFields($entityTypeId, null, $userId);
		$fieldIds = [];
		foreach ($factory->getFieldsCollection() as $fieldId => $field)
		{
			if (
				$field->isDisplayed()
				&& !in_array($field->getType(), [Field::TYPE_FILE, Field::TYPE_CRM_PRODUCT_ROW], true)
				&& !in_array($fieldId, $inaccessibleFields, true)
			)
			{
				$fieldIds[] = $fieldId;
			}
		}

		return $fieldIds;
	}

	private function verifyMergedGroupPage(
		int $runId,
		int $groupId,
		int $survivorId,
		int $entityTypeId,
		array $run,
	): bool
	{
		$cursor = (int)($run['AUTO_MERGE_VERIFY_CURSOR'] ?? 0);
		$current = $this->runs->getById($runId);
		if ($current === null || (int)$current['AUTO_MERGE_GROUP_ID'] !== $groupId
			|| (int)$current['AUTO_MERGE_VERIFY_CURSOR'] !== $cursor)
		{
			return false;
		}
		$run = $current;
		$entityIds = $this->groups->getGroupEntityIdsPage($runId, $groupId, $cursor, self::READ_CHUNK_SIZE);
		$factory = Container::getInstance()->getFactory($entityTypeId);
		if ($factory === null)
		{
			throw new \RuntimeException('No CRM factory for entity type ' . $entityTypeId);
		}

		$liveIds = [];
		if ($entityIds !== [])
		{
			$items = $factory->getDataClass()::getList([
				'select' => [Item::FIELD_NAME_ID],
				'filter' => ['@' . Item::FIELD_NAME_ID => $entityIds],
			]);
			while ($item = $items->fetch())
			{
				$liveIds[] = (int)$item[Item::FIELD_NAME_ID];
				if ((int)$item[Item::FIELD_NAME_ID] !== $survivorId)
				{
					$this->finishGroup($runId, $groupId);

					return false;
				}
			}
		}
		$iteration = $this->groupProgress($run, $entityIds, $liveIds);

		if (count($entityIds) === self::READ_CHUNK_SIZE)
		{
			$this->runs->advanceProgress($runId, [
				'AUTO_MERGE_VERIFY_CURSOR' => $entityIds[array_key_last($entityIds)],
				'AUTO_MERGE_PICK_STATE' => $iteration->toJson(),
			]);

			return false;
		}

		$this->finishMergedGroup($runId, $groupId, $survivorId, $factory, $iteration);

		return false;
	}

	private function finishMergedGroup(
		int $runId, int $groupId, int $survivorId, Factory $factory, RunIterationState $iteration,
	): void
	{
		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			$connection = Application::getConnection();
			$transactionLevel = new \ReflectionProperty($connection, 'transactionLevel');
			if ((int)$transactionLevel->getValue($connection) !== 0)
			{
				throw new \LogicException('Duplicate result synchronization requires its own transaction');
			}

			try
			{
				$connection->startTransaction();
				$run = $this->runs->getById($runId);
				if (
					$run !== null
					&& (int)$run['AUTO_MERGE_GROUP_ID'] === $groupId
					&& (int)$run['AUTO_MERGE_GROUP_CURSOR'] < $groupId
				)
				{
					$this->runs->advanceProgress($runId, ['AUTO_MERGE_PICK_STATE' => $iteration->toJson()]);
					if (
						$this->groups->hasGroupEntity($runId, $groupId, $survivorId)
						&& $this->survivorExists($factory, $survivorId)
						&& $this->groups->deleteGroup($runId, $groupId)
					)
					{
						$this->runs->decreaseFoundGroups($runId);
					}

					$this->runs->finishGroup($runId, $groupId);
				}
				$connection->commitTransaction();
			}
			catch (\Throwable $exception)
			{
				if ((int)$transactionLevel->getValue($connection) > 0)
				{
					$connection->rollbackTransaction();
				}
				else
				{
					// COMMIT can fail after the driver has already reset its nesting counter.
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

	private function survivorExists(Factory $factory, int $survivorId): bool
	{
		return $factory->getDataClass()::getList([
			'select' => [Item::FIELD_NAME_ID],
			'filter' => [Item::FIELD_NAME_ID => $survivorId],
		])->fetch() !== false;
	}

	private function finishGroup(int $runId, int $groupId): void
	{
		$run = $this->runs->getById($runId);
		if ($run === null || (int)$run['AUTO_MERGE_GROUP_ID'] !== $groupId
			|| (int)$run['AUTO_MERGE_GROUP_CURSOR'] >= $groupId)
		{
			return;
		}
		$state = RunIterationState::fromJson($run['AUTO_MERGE_PICK_STATE'] ?? null);
		$ids = $this->groups->getGroupEntityIdsPage(
			$runId, $groupId, $state->groupFinalizeCursor, self::READ_CHUNK_SIZE,
		);
		$liveIds = [];
		if ($ids !== [])
		{
			$factory = Container::getInstance()->getFactory((int)$run['ENTITY_TYPE_ID']);
			if ($factory === null)
			{
				throw new \RuntimeException('No CRM factory for entity type ' . $run['ENTITY_TYPE_ID']);
			}
			$liveIds = array_map('intval', array_column($factory->getDataClass()::getList([
				'select' => [Item::FIELD_NAME_ID], 'filter' => ['@' . Item::FIELD_NAME_ID => $ids],
			])->fetchAll(), Item::FIELD_NAME_ID));
		}
		$state = $this->groupProgress($run, $ids, $liveIds);
		$this->runs->advanceProgress($runId, [
			'AUTO_MERGE_ENTITY_SCAN_CURSOR' => self::FINALIZING_SCAN_CURSOR,
			'AUTO_MERGE_PICK_STATE' => $state->toJson(),
		]);
		if (count($ids) === self::READ_CHUNK_SIZE)
		{
			return;
		}
		$this->runs->finishGroup($runId, $groupId);
	}

	private function groupProgress(array $run, array $ids, array $liveIds): RunIterationState
	{
		$state = RunIterationState::fromJson($run['AUTO_MERGE_PICK_STATE'] ?? null);
		$ids = array_values(array_filter($ids, static fn(int $id): bool => $id > $state->groupFinalizeCursor));
		$state->groupFinalizeDelta += $this->entityProgress->completedAfterGroup($run, $ids, $liveIds);
		if ($ids !== [])
		{
			$state->groupFinalizeCursor = $ids[array_key_last($ids)];
		}

		return $state;
	}
}
