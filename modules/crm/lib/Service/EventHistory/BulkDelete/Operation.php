<?php

namespace Bitrix\Crm\Service\EventHistory\BulkDelete;

use Bitrix\Crm\Service\Container;
use Bitrix\Main\Application;

class Operation
{
	private const BATCH_SIZE = 50;
	private const SNAPSHOT_BATCH_SIZE = 500;
	private const SNAPSHOT_BATCHES_PER_REQUEST = 10;
	private const MAX_REASONS = 10;
	private const INITIAL_STATE_DELETABLE = 'deletable';
	private const INITIAL_STATE_DENIED = 'denied';
	private const INITIAL_STATE_NOT_VISIBLE = 'not_visible';
	private const INITIAL_STATE_PROTECTED = 'protected';

	private ContextStore $store;
	private SelectionProvider $provider;

	public function __construct(?ContextStore $store = null, ?SelectionProvider $provider = null)
	{
		$this->store = $store ?? new ContextStore();
		$this->provider = $provider ?? new SelectionProvider();
	}

	public function prepare(string $selectionRef): array
	{
		$this->assertAccess();
		$selection = $this->store->getOwned($selectionRef, $this->getCurrentUserId());
		if ($selection['purpose'] === 'operation' && ($selection['state'] ?? null) === 'prepared')
		{
			return $this->prepared($selectionRef, $selection);
		}
		if ($selection['purpose'] !== 'selection')
		{
			throw new \RuntimeException('INVALID_CONTEXT');
		}
		$hasUpperId = array_key_exists('upperId', $selection);
		$hasCount = array_key_exists('count', $selection);
		if ($hasUpperId !== $hasCount)
		{
			throw new \RuntimeException('INVALID_CONTEXT');
		}
		if ($hasUpperId)
		{
			$upperId = $selection['upperId'];
			$count = $selection['count'];
			if (
				!is_int($upperId)
				|| !is_int($count)
				|| $upperId < 0
				|| $count < 0
				|| ($count > 0 && $upperId <= 0)
			)
			{
				throw new \RuntimeException('INVALID_CONTEXT');
			}
		}
		else
		{
			if ($selection['mode'] === 'explicit')
			{
				$upperId = max($selection['ids']);
			}
			else
			{
				$upperId = $this->getUpperId($selection['filter']);
			}
		}
		$total = $hasCount ? $count : $this->countRows($selection['filter'], $upperId);
		if ($total < 0)
		{
			throw new \RuntimeException('INVALID_CONTEXT');
		}
		$selectedIds = $selection['mode'] === 'explicit' ? $selection['ids'] : [];
		$snapshotRef = $selection['snapshotRef'] ?? null;
		$afterId = $selection['preparationAfterId'] ?? 0;
		$count = $selection['preparationCount'] ?? 0;
		$offset = $selection['preparationOffset'] ?? 0;
		if ($snapshotRef === null)
		{
			$snapshotRef = $this->store->createSnapshot();
		}
		$preparationSaved = false;
		if (
			!is_string($snapshotRef)
			|| !is_int($afterId)
			|| !is_int($count)
			|| !is_int($offset)
			|| $afterId < 0
			|| $count < 0
			|| $offset < 0
		)
		{
			throw new \RuntimeException('INVALID_CONTEXT');
		}
		try
		{
			$complete = false;
			$selected = array_fill_keys($selectedIds, true);
			for ($batch = 0; $batch < self::SNAPSHOT_BATCHES_PER_REQUEST; $batch++)
			{
				$ids = $this->fetchSnapshotIds(
					$selection['filter'], $afterId, $upperId, self::SNAPSHOT_BATCH_SIZE, $selectedIds,
				);
				if ($ids === [])
				{
					$complete = true;
					break;
				}
				foreach ($ids as $id)
				{
					if (
						!is_int($id)
						|| $id <= $afterId
						|| $id > $upperId
						|| ($selected !== [] && !isset($selected[$id]))
					)
					{
						throw new \RuntimeException('INVALID_CONTEXT');
					}
					$afterId = $id;
				}
				$offset = $this->store->appendSnapshotAt($snapshotRef, $offset, $ids);
				$count += count($ids);
				if (count($ids) < self::SNAPSHOT_BATCH_SIZE)
				{
					$complete = true;
					break;
				}
			}
			$this->store->saveSelectionPreparation($selectionRef, $snapshotRef, $afterId, $count, $offset);
			$preparationSaved = true;
			if (!$complete)
			{
				return [
					'done' => false,
					'selectionRef' => $selectionRef,
					'processed' => $count,
					'total' => $total,
				];
			}
			if ($count === 0)
			{
				$this->store->deleteSnapshot($snapshotRef);
				$this->store->clearSelectionPreparation($selectionRef);
				throw new \RuntimeException('EMPTY_SELECTION');
			}
			$ref = $this->store->promoteSelectionFromSnapshot($selectionRef, $snapshotRef, $count, $upperId);
		}
		catch (\Throwable $exception)
		{
			if (($selection['snapshotRef'] ?? null) === null && !$preparationSaved)
			{
				$this->store->deleteSnapshot($snapshotRef);
			}
			throw $exception;
		}

		return $this->prepared($ref, [
			'mode' => $selection['mode'],
			'count' => $count,
		]);
	}

	private function prepared(string $operationRef, array $operation): array
	{
		return [
			'done' => true,
			'operationRef' => $operationRef,
			'scope' => [
				'mode' => $operation['mode'],
				'count' => $operation['count'],
				'allPages' => $operation['mode'] === 'filter',
				'protectedMayRemain' => true,
			],
		];
	}

	public function start(string $operationRef): array
	{
		$this->assertAccess();

		return $this->store->withOperationLock($operationRef, function (array &$operation) use ($operationRef): array {
			if ($operation['state'] === 'prepared')
			{
				$operation['state'] = 'running';
				$operation['nextStepRef'] = $this->newStepRef();
				$operation['inFlight'] = null;
				$this->armStep($operation);
			}

			return $this->progress($operationRef, $operation);
		});
	}

	public function step(string $operationRef, string $stepRef): array
	{
		$this->assertAccess();

		return $this->store->withOperationLock(
			$operationRef,
			function (array &$operation) use ($operationRef, $stepRef): array {
				if ($stepRef !== '' && $stepRef === ($operation['lastStepRef'] ?? null))
				{
					return $operation['lastResponse'];
				}
				if (
					$operation['state'] !== 'running'
					|| $stepRef === ''
					|| $stepRef !== ($operation['nextStepRef'] ?? null)
				)
				{
					throw new \RuntimeException('INVALID_STEP');
				}
				$journal = null;
				if (!$this->store->supportsCheckpoint())
				{
					$checkpoint = $this->store->readStepCheckpoint($operation['snapshotRef'], $stepRef);
					if (($checkpoint['state'] ?? null) === 'completed')
					{
						$savedOperation = $checkpoint['payload']['operation'] ?? null;
						if (
							!is_array($savedOperation)
							|| ($savedOperation['lastStepRef'] ?? null) !== $stepRef
							|| !is_array($savedOperation['lastResponse'] ?? null)
						)
						{
							throw new \RuntimeException('OPERATION_FAILED');
						}
						$operation = $savedOperation;

						return $operation['lastResponse'];
					}
					if (($checkpoint['state'] ?? null) === 'pending')
					{
						$journal = $checkpoint['payload']['journal'] ?? null;
						if (!is_array($journal))
						{
							throw new \RuntimeException('OPERATION_FAILED');
						}
						$this->recoverInterruptedStep($operation, $journal);
					}
				}
				try
				{
					if ($journal === null && ($operation['inFlight'] ?? null) !== null)
					{
						$journal = $this->normalizeJournal($operation);
						$this->recoverInterruptedStep($operation, $journal);
					}
					elseif (
						$journal === null
						&& !$this->store->supportsCheckpoint()
						&& !$this->isArmedStepValid($operation, $stepRef)
					)
					{
						$journal = $this->createJournal($operation, $operation['armedIds'] ?? []);
						$this->recoverInterruptedStep($operation, $journal);
					}
					elseif ($journal === null)
					{
						$journal = $this->executeStep($operationRef, $stepRef, $operation);
					}
				}
				catch (\Throwable)
				{
					$journal ??= $this->normalizeJournal($operation);
					$this->recoverInterruptedStep($operation, $journal, true);
				}
				$this->finalizeStep($operationRef, $stepRef, $operation, $journal);
				if (!$this->store->supportsCheckpoint())
				{
					$this->store->writeStepCheckpoint(
						$operation['snapshotRef'],
						$stepRef,
						'completed',
						['operation' => $operation],
					);
				}

				return $operation['lastResponse'];
			},
		);
	}

	public function cancel(string $operationRef): array
	{
		$this->assertAccess();

		return $this->store->withOperationLock($operationRef, function (array &$operation) use ($operationRef): array {
			if ($operation['state'] === 'running' || $operation['state'] === 'prepared')
			{
				$operation['state'] = 'cancelled';
				unset(
					$operation['nextStepRef'],
					$operation['armedStepRef'],
					$operation['armedIds'],
					$operation['inFlight'],
				);
				$this->releaseSnapshot($operation);
				$operation['lastResponse'] = $this->progress($operationRef, $operation);
			}
			if ($operation['state'] === 'cancelled')
			{
				return $operation['lastResponse'];
			}

			return $this->progress($operationRef, $operation);
		});
	}

	private function executeStep(string $ref, string $stepRef, array &$operation): array
	{
		$operation['position'] = $this->getPosition($operation);
		$batch = $this->nextBatch($operation);
		$batchIds = $batch['ids'];
		$journal = $this->createJournal($operation, $batchIds);
		$operation['inFlight'] = $journal;
		$transactionStarted = false;
		try
		{
			$this->beginBatchTransaction();
			$transactionStarted = true;
			$journal['eventFiles'] = $this->lockBatch($batchIds);
			$rows = $this->fetchRows(
				$operation['filter'],
				$operation['afterId'],
				$operation['upperId'],
				self::BATCH_SIZE,
				$batchIds,
			);
			$rowsById = array_column($rows, null, 'ID');
			$journal['initialStates'] = $this->getInitialStates($batchIds, $rowsById);
			$operation['inFlight'] = $journal;
			$this->store->checkpoint($ref, $operation);
			if (!$this->store->supportsCheckpoint())
			{
				$this->store->writeStepCheckpoint(
					$operation['snapshotRef'],
					$stepRef,
					'pending',
					['journal' => $journal],
				);
			}
			$refreshAfterDelete = $this->hasDeleteEventHandlers();
			foreach ($batchIds as $id)
			{
				$row = $refreshAfterDelete
					? $this->findVisible($id, $operation['filter'])
					: ($rowsById[$id] ?? null)
				;
				$this->processRow($operation, $id, $row);
				$operation['position']++;
				$operation['afterId'] = $id;
			}
			$operation['snapshotOffset'] = $batch['offset'];
			$this->commitBatchTransaction();
			$transactionStarted = false;
			$this->cleanupDeletedEventFiles($journal['eventFiles']);
		}
		catch (\Throwable $exception)
		{
			try
			{
				if ($transactionStarted)
				{
					$this->rollbackBatchTransaction();
				}
			}
			finally
			{
				$this->restoreJournalBase($operation, $journal);
			}

			throw $exception;
		}
		if ($this->getPosition($operation) >= $operation['count'])
		{
			if ($this->processed($operation) !== $operation['count'])
			{
				$this->recoverInterruptedStep($operation, $journal);

				return $journal;
			}
			$operation['state'] = 'completed';
			unset($operation['nextStepRef'], $operation['armedStepRef'], $operation['armedIds']);
			if ($this->store->supportsCheckpoint())
			{
				$this->releaseSnapshot($operation);
			}
		}
		else
		{
			$operation['nextStepRef'] = $this->newStepRef();
			$this->armStep($operation);
		}

		return $journal;
	}

	private function getInitialStates(array $ids, array $rowsById): array
	{
		$states = [];
		$isPortalAdmin = $this->isPortalAdmin();
		$currentUserId = $this->getCurrentUserId();
		foreach ($ids as $id)
		{
			$row = $rowsById[$id] ?? null;
			$state = self::INITIAL_STATE_DELETABLE;
			if ($row === null)
			{
				$state = self::INITIAL_STATE_NOT_VISIBLE;
			}
			elseif ((int)$row['EVENT_TYPE'] === \CCrmEvent::TYPE_DELETE)
			{
				$state = self::INITIAL_STATE_PROTECTED;
			}
			elseif (
				!$isPortalAdmin
				&& ((int)$row['ASSIGNED_BY_ID'] !== $currentUserId
					|| (int)$row['EVENT_TYPE'] !== \CCrmEvent::TYPE_USER)
			)
			{
				$state = self::INITIAL_STATE_DENIED;
			}
			$states[$id] = $state;
		}

		return $states;
	}

	private function restoreJournalBase(array &$operation, array $journal): void
	{
		foreach (['position', 'snapshotOffset', 'afterId', 'deleted', 'skipped', 'failed', 'reasons'] as $key)
		{
			$operation[$key] = $journal[$key];
		}
	}

	private function processRow(array &$operation, int $id, ?array $row): void
	{
		$this->assertAccess();
		if ($row === null)
		{
			$this->record($operation, 'skipped', 'NO_LONGER_VISIBLE');

			return;
		}
		if ((int)$row['EVENT_TYPE'] === \CCrmEvent::TYPE_DELETE)
		{
			$this->record($operation, 'skipped', 'PROTECTED');
		}
		elseif (
			!$this->isPortalAdmin()
			&& ((int)$row['ASSIGNED_BY_ID'] !== $this->getCurrentUserId()
				|| (int)$row['EVENT_TYPE'] !== \CCrmEvent::TYPE_USER)
		)
		{
			$this->record($operation, 'failed', 'DELETE_DENIED');
		}
		else
		{
			if ($this->deleteRelation($id))
			{
				$operation['deleted']++;
			}
			else
			{
				$this->record($operation, 'failed', 'DELETE_FAILED');
			}
		}
	}

	private function armStep(array &$operation): void
	{
		if ($this->store->supportsCheckpoint())
		{
			return;
		}
		$operation['armedStepRef'] = $operation['nextStepRef'];
		$operation['armedIds'] = $this->nextBatch($operation)['ids'];
	}

	private function isArmedStepValid(array $operation, string $stepRef): bool
	{
		return $stepRef === ($operation['armedStepRef'] ?? null);
	}

	private function createJournal(array $operation, array $ids): array
	{
		return [
			'ids' => array_values($ids),
			'position' => $this->getPosition($operation),
			'snapshotOffset' => $operation['snapshotOffset'],
			'afterId' => $operation['afterId'],
			'deleted' => $operation['deleted'],
			'skipped' => $operation['skipped'],
			'failed' => $operation['failed'],
			'reasons' => $operation['reasons'],
		];
	}

	private function normalizeJournal(array $operation): array
	{
		$inFlight = $operation['inFlight'] ?? null;
		if (is_array($inFlight) && isset($inFlight['ids']))
		{
			return $inFlight;
		}
		$ids = is_array($inFlight) ? $inFlight : [$inFlight];

		return $this->createJournal($operation, array_values(array_filter($ids, 'is_int')));
	}

	private function recoverInterruptedStep(array &$operation, array $journal, bool $preserveProgress = false): void
	{
		$this->cleanupDeletedEventFiles($journal['eventFiles'] ?? []);
		$processedInStep = 0;
		if ($preserveProgress)
		{
			$processedInStep = max(0, $this->getPosition($operation) - $journal['position']);
		}
		else
		{
			$this->restoreJournalBase($operation, $journal);
		}
		foreach (array_slice($journal['ids'], $processedInStep) as $id)
		{
			$initialState = $journal['initialStates'][$id] ?? null;
			if ($initialState === self::INITIAL_STATE_NOT_VISIBLE)
			{
				$this->record($operation, 'skipped', 'NO_LONGER_VISIBLE');
			}
			elseif ($initialState === self::INITIAL_STATE_PROTECTED)
			{
				$this->record($operation, 'skipped', 'PROTECTED');
			}
			elseif ($initialState === self::INITIAL_STATE_DENIED)
			{
				$this->record($operation, 'failed', 'DELETE_DENIED');
			}
			else
			{
				$row = $this->findVisible($id, $operation['filter']);
				if ($row !== null && (int)$row['EVENT_TYPE'] === \CCrmEvent::TYPE_DELETE)
				{
					$this->record($operation, 'skipped', 'PROTECTED');
				}
				elseif ($row !== null)
				{
					$this->record($operation, 'failed', 'DELETE_FAILED');
				}
				elseif ($this->findRelation($id) !== null)
				{
					$this->record($operation, 'skipped', 'NO_LONGER_VISIBLE');
				}
				elseif ($initialState === self::INITIAL_STATE_DELETABLE)
				{
					$operation['deleted']++;
				}
				else
				{
					$this->record($operation, 'failed', 'DELETE_FAILED');
				}
			}
			$operation['position']++;
			$operation['afterId'] = $id;
		}
		$operation['state'] = 'failed';
		$operation['uncertain'] = true;
		unset($operation['nextStepRef'], $operation['armedStepRef'], $operation['armedIds']);
		if ($this->store->supportsCheckpoint())
		{
			$this->releaseSnapshot($operation);
		}
	}

	private function finalizeStep(string $ref, string $stepRef, array &$operation, array $journal): void
	{
		$operation['lastStepRef'] = $stepRef;
		unset($operation['inFlight']);
		$operation['lastResponse'] = $this->progress($ref, $operation);
		try
		{
			$this->store->checkpoint($ref, $operation);
		}
		catch (\Throwable)
		{
			$operation['inFlight'] = $journal;
			$this->recoverInterruptedStep($operation, $journal, true);
			unset($operation['inFlight']);
			$operation['lastResponse'] = $this->progress($ref, $operation);
		}
	}

	protected function assertAccess(): void
	{
		$container = Container::getInstance();
		$permissions = $container->getUserPermissions();
		if (
			$this->getCurrentUserId() <= 0
			|| $container->getContext()->getUserId() !== $this->getCurrentUserId()
			|| !$permissions->isAdmin()
			|| !$permissions->event()->canRead()
			|| !$container->getIntranetToolsManager()->checkCrmAvailability()
		)
		{
			throw new \RuntimeException('ACCESS_DENIED');
		}
	}

	protected function getCurrentUserId(): int
	{
		return (int)($GLOBALS['USER'] ?? null)?->GetID();
	}

	protected function isPortalAdmin(): bool
	{
		return Container::getInstance()->getUserPermissions()->isAdmin();
	}

	protected function getUpperId(array $filter): int
	{
		return $this->provider->getUpperId($filter);
	}

	protected function countRows(array $filter, int $upperId): int
	{
		return $this->provider->count($filter, $upperId);
	}

	protected function fetchSnapshotIds(array $filter, int $afterId, int $upperId, int $limit, array $ids): array
	{
		return $this->provider->fetchIds($filter, $afterId, $upperId, $limit, $ids);
	}

	protected function fetchRows(array $filter, int $after, int $upper, int $limit, array $ids): array
	{
		return $this->provider->fetch($filter, $after, $upper, $limit, $ids);
	}

	protected function findVisible(int $id, array $filter): ?array
	{
		return $this->provider->findVisible($id, $filter);
	}

	protected function findRelation(int $id): ?array
	{
		return $this->provider->findVisible($id, []);
	}

	protected function hasDeleteEventHandlers(): bool
	{
		return \Bitrix\Main\EventManager::getInstance()->findEventHandlers('crm', 'OnBeforeCrmEventDelete') !== [];
	}

	protected function beginBatchTransaction(): void
	{
		Application::getConnection()->startTransaction();
	}

	protected function lockBatch(array $ids): array
	{
		$ids = array_map('intval', $ids);
		$idList = implode(',', $ids);
		$connection = Application::getConnection();
		$relations = $connection->query(
			'SELECT ID, EVENT_ID FROM b_crm_event_relations'
			. ' WHERE ID IN (' . $idList . ') ORDER BY ID FOR UPDATE',
		);
		$eventIds = [];
		while ($row = $relations->fetch())
		{
			$eventIds[(int)$row['EVENT_ID']] = (int)$row['EVENT_ID'];
		}
		if ($eventIds === [])
		{
			return [];
		}
		$events = $connection->query(
			'SELECT ID, FILES FROM b_crm_event'
			. ' WHERE ID IN (' . implode(',', $eventIds) . ') ORDER BY ID FOR UPDATE',
		);
		$eventFiles = [];
		while ($row = $events->fetch())
		{
			$files = unserialize((string)$row['FILES'], ['allowed_classes' => false]);
			if (is_array($files) && $files !== [])
			{
				$eventFiles[(int)$row['ID']] = array_values(array_unique(array_map('intval', $files)));
			}
		}

		return $eventFiles;
	}

	protected function commitBatchTransaction(): void
	{
		Application::getConnection()->commitTransaction();
	}

	protected function rollbackBatchTransaction(): void
	{
		Application::getConnection()->rollbackTransaction();
	}

	protected function cleanupDeletedEventFiles(array $eventFiles): void
	{
		if ($eventFiles === [])
		{
			return;
		}
		$eventIds = array_map('intval', array_keys($eventFiles));
		$existingEvents = Application::getConnection()->query(
			'SELECT ID FROM b_crm_event WHERE ID IN (' . implode(',', $eventIds) . ')',
		);
		while ($row = $existingEvents->fetch())
		{
			unset($eventFiles[(int)$row['ID']]);
		}
		foreach ($eventFiles as $fileIds)
		{
			foreach ($fileIds as $fileId)
			{
				\CFile::Delete((int)$fileId);
			}
		}
	}

	protected function deleteRelation(int $id): bool
	{
		return (bool)(new \CCrmEvent())->Delete($id, ['SKIP_FILES' => true]);
	}

	private function newStepRef(): string
	{
		return bin2hex(random_bytes(32));
	}

	private function nextBatch(array $operation): array
	{
		return $this->store->readSnapshot(
			$operation['snapshotRef'],
			$operation['snapshotOffset'],
			min(self::BATCH_SIZE, $operation['count'] - $this->getPosition($operation)),
		);
	}

	private function getPosition(array $operation): int
	{
		if (isset($operation['position']) && is_int($operation['position']))
		{
			return $operation['position'];
		}
		return 0;
	}

	private function releaseSnapshot(array &$operation): void
	{
		if (is_string($operation['snapshotRef'] ?? null))
		{
			$this->store->deleteSnapshot($operation['snapshotRef']);
		}
		unset($operation['snapshotRef'], $operation['snapshotOffset']);
	}

	private function record(array &$operation, string $counter, string $code, int $count = 1): void
	{
		$operation[$counter] += $count;
		if (isset($operation['reasons'][$code]) || count($operation['reasons']) < self::MAX_REASONS)
		{
			$operation['reasons'][$code] = ($operation['reasons'][$code] ?? 0) + $count;
		}
	}

	private function processed(array $operation): int
	{
		return $operation['deleted'] + $operation['skipped'] + $operation['failed'];
	}

	private function progress(string $ref, array $operation): array
	{
		$progress = [
			'operationRef' => $ref,
			'state' => $operation['state'],
			'done' => $operation['state'] !== 'running',
			'processed' => $this->processed($operation),
			'deleted' => $operation['deleted'],
			'skipped' => $operation['skipped'],
			'failed' => $operation['failed'],
			'reasons' => [],
		];
		foreach ($operation['reasons'] as $code => $count)
		{
			$progress['reasons'][] = ['code' => $code, 'count' => $count];
		}
		if (isset($operation['nextStepRef']))
		{
			$progress['nextStepRef'] = $operation['nextStepRef'];
		}
		if (!empty($operation['uncertain']))
		{
			$progress['uncertain'] = true;
		}

		return $progress;
	}
}
