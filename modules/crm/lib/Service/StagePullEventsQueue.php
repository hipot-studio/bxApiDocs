<?php

namespace Bitrix\Crm\Service;

use Bitrix\Crm\EO_Status;
use Bitrix\Crm\Integration\PullManager;
use Bitrix\Crm\Kanban\Entity;
use Bitrix\Crm\StatusTable;
use Bitrix\Crm\Traits\BackgroundProcessor;

/**
 * @internal
 *
 * Collects stage changes made during the request and sends kanban stage pull events after the response.
 * Before sending, each recorded stage is checked against the DB, so a stage gets at most one event
 * that describes its final state.
 */
final class StagePullEventsQueue
{
	use BackgroundProcessor;

	private const OPERATION_ADD = 'add';
	private const OPERATION_UPDATE = 'update';
	private const OPERATION_DELETE = 'delete';
	private const OLD_INVOICE_ENTITY_ID = 'INVOICE_STATUS';

	/** @var array<string, array<string, array{operation: string, deletedRow: ?array, eventId: ?string, payloadSort: ?int}>> */
	private array $queue = [];
	private ?string $eventId = null;
	private int $recordingSuspensions = 0;

	public function onStageAdded(string $entityId, string $statusId): void
	{
		$this->record($entityId, $statusId, self::OPERATION_ADD);
	}

	/**
	 * @param int|null $payloadSort Sort sent in the event instead of the stored one.
	 * The kanban sends the sort the stage got before normalization, the board places the column by it.
	 */
	public function onStageUpdated(string $entityId, string $statusId, ?int $payloadSort = null): void
	{
		$this->record($entityId, $statusId, self::OPERATION_UPDATE, payloadSort: $payloadSort);
	}

	public function onStageDeleted(array $storedRow): void
	{
		$this->record(
			(string)($storedRow['ENTITY_ID'] ?? ''),
			(string)($storedRow['STATUS_ID'] ?? ''),
			self::OPERATION_DELETE,
			$storedRow,
		);
	}

	public function useEventId(?string $eventId): void
	{
		$this->eventId = ($eventId === '') ? null : $eventId;
	}

	/**
	 * Runs the callback without recording stage changes it makes,
	 * e.g. side shifts of neighbouring stages that must not produce their own events.
	 *
	 * @template T
	 * @param callable(): T $callback
	 * @return T
	 */
	public function withoutRecording(callable $callback): mixed
	{
		$this->recordingSuspensions++;
		try
		{
			return $callback();
		}
		finally
		{
			$this->recordingSuspensions--;
		}
	}

	public function flush(): void
	{
		$queue = $this->queue;
		$this->queue = [];

		if (empty($queue))
		{
			return;
		}

		$entityTypes = \CCrmStatus::GetEntityTypes();
		foreach ($queue as $entityId => $records)
		{
			$entityType = $entityTypes[$entityId] ?? null;
			$entityTypeId = $this->resolveEntityTypeId($entityId, $entityType);
			if ($entityTypeId === null)
			{
				continue;
			}

			$entityTypeName = \CCrmOwnerType::ResolveName($entityTypeId);
			$kanbanEntity = Entity::getInstance($entityTypeName);
			if (!$kanbanEntity)
			{
				continue;
			}

			$this->sendEvents(
				$kanbanEntity,
				$entityTypeName,
				$entityType['CATEGORY_ID'] ?? null,
				$entityId,
				$records,
			);
		}
	}

	protected function process(): void
	{
		$this->flush();
	}

	private function resolveEntityTypeId(string $entityId, mixed $entityType): ?int
	{
		if (!is_array($entityType) || !isset($entityType['SEMANTIC_INFO']))
		{
			return null;
		}

		if (isset($entityType['ENTITY_TYPE_ID']))
		{
			return (int)$entityType['ENTITY_TYPE_ID'];
		}

		// Old invoice statuses are described without ENTITY_TYPE_ID.
		if ($entityId === self::OLD_INVOICE_ENTITY_ID)
		{
			return \CCrmOwnerType::Invoice;
		}

		return null;
	}

	private function record(
		string $entityId,
		string $statusId,
		string $operation,
		?array $deletedRow = null,
		?int $payloadSort = null,
	): void
	{
		if (
			$this->recordingSuspensions > 0
			|| $entityId === ''
			|| $statusId === ''
			|| !PullManager::getInstance()->isEnabled()
		)
		{
			return;
		}

		$record = $this->queue[$entityId][$statusId] ?? [
			'operation' => $operation,
			'deletedRow' => null,
			'eventId' => null,
			'payloadSort' => null,
		];

		if ($deletedRow !== null)
		{
			$record['deletedRow'] = $deletedRow;
		}

		if ($this->eventId !== null)
		{
			$record['eventId'] = $this->eventId;
		}

		if ($payloadSort !== null)
		{
			$record['payloadSort'] = $payloadSort;
		}

		$this->queue[$entityId][$statusId] = $record;

		$this->ensureProcessingScheduled();
	}

	private function sendEvents(
		Entity $kanbanEntity,
		string $entityTypeName,
		mixed $entityTypeCategoryId,
		string $entityId,
		array $records,
	): void
	{
		$storedStages = $this->fetchStoredStages($entityId, array_map('strval', array_keys($records)));
		$pullManager = PullManager::getInstance();

		foreach ($records as $statusId => $record)
		{
			$statusId = (string)$statusId;
			$storedStage = $storedStages[$statusId] ?? null;

			if ($storedStage !== null)
			{
				$params = $this->makeParams(
					$entityTypeName,
					$entityTypeCategoryId ?? $storedStage->getCategoryId(),
					$record['eventId'],
				);
				$item = $kanbanEntity->createPullStageByObj($storedStage);
				if ($record['payloadSort'] !== null)
				{
					// Only crm.kanban passes the sort, after it has renumbered every stage in the order of the board.
					$item['sort'] = $record['payloadSort'];
					$item['sortNormalized'] = true;
				}

				if ($record['operation'] === self::OPERATION_ADD)
				{
					$pullManager->sendStageAddedEvent($item, $params);
				}
				else
				{
					$pullManager->sendStageUpdatedEvent($item, $params);
				}

				continue;
			}

			if ($record['operation'] === self::OPERATION_ADD || $record['deletedRow'] === null)
			{
				continue;
			}

			$deletedRow = $record['deletedRow'];
			$pullManager->sendStageDeletedEvent(
				$kanbanEntity->createPullStage($deletedRow),
				$this->makeParams(
					$entityTypeName,
					$entityTypeCategoryId ?? $deletedRow['CATEGORY_ID'] ?? null,
					$record['eventId'],
				),
			);
		}
	}

	/**
	 * @param string[] $statusIds
	 * @return array<string, EO_Status>
	 */
	private function fetchStoredStages(string $entityId, array $statusIds): array
	{
		$collection = StatusTable::getList([
			'select' => ['*'],
			'filter' => [
				'=ENTITY_ID' => $entityId,
				'@STATUS_ID' => $statusIds,
			],
		])->fetchCollection();

		$stages = [];
		foreach ($collection as $stage)
		{
			$stages[(string)$stage->getStatusId()] = $stage;
		}

		return $stages;
	}

	private function makeParams(string $entityTypeName, mixed $categoryId, ?string $eventId): array
	{
		$params = [
			'TYPE' => $entityTypeName,
			'CATEGORY_ID' => (int)($categoryId ?? 0),
		];

		if ($eventId !== null)
		{
			$params['EVENT_ID'] = $eventId;
		}

		return $params;
	}
}
