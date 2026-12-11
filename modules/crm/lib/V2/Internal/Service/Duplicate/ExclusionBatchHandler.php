<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Duplicate;

use Bitrix\Crm\Controller\Autorun\Contract\BatchOperationHandler;
use Bitrix\Crm\Controller\Autorun\Contract\IncrementalPreparationHandler;
use Bitrix\Crm\Controller\Autorun\Dto\PreparedData;
use Bitrix\Crm\Controller\Autorun\Dto\Progress;
use Bitrix\Crm\Controller\ErrorCode;
use Bitrix\Crm\Item;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\Service\UserPermissions;
use Bitrix\Crm\V2\Internal\Access\Duplicate\DuplicateSearchAccess;
use Bitrix\Crm\V2\Internal\Access\Duplicate\SearchAccess;
use Bitrix\Crm\V2\Internal\Entity\Duplicate\ExclusionBatchPreparedData;
use Bitrix\Crm\V2\Internal\Entity\Duplicate\ExclusionQuery;
use Bitrix\Crm\V2\Internal\Repository\Duplicate\ExclusionRepository;
use Bitrix\Main\Error;
use Bitrix\Main\Result;

class ExclusionBatchHandler implements IncrementalPreparationHandler, BatchOperationHandler
{
	public function __construct(
		private readonly ExclusionSelection $selection = new ExclusionSelection(),
		private readonly ExclusionRestorer $restorer = new ExclusionRestorer(),
		private readonly ExclusionRepository $repository = new ExclusionRepository(),
		private readonly SearchAccess $access = new SearchAccess(),
		private readonly DuplicateSearchAccess $availability = new DuplicateSearchAccess(),
		private readonly SearchStorageSchemaInterface $schema = new SearchStorageSchema(),
	)
	{
	}

	public function prepare(int $userId, array $params): PreparedData
	{
		$entityTypeId = $this->normalizePositiveInteger($params['entityTypeId'] ?? null);
		$entityIds = $this->normalizeEntityIds($params['entityIds'] ?? []);
		if (
			array_diff(array_keys($params), ['entityTypeId', 'gridId', 'mode', 'filter', 'entityIds', 'requestId']) !== []
			|| $entityTypeId === null
			|| !is_string($params['gridId'] ?? null) || trim($params['gridId']) === ''
			|| !in_array($params['mode'] ?? null, ['page', 'all'], true)
			|| !is_array($params['filter'] ?? [])
			|| ($params['mode'] === 'all' && array_key_exists('entityIds', $params))
			|| $entityIds === null
			|| ($params['mode'] === 'page' && $entityIds === [])
		)
		{
			throw new \InvalidArgumentException('INVALID_ARGUMENT');
		}
		$query = new ExclusionQuery($params['filter'] ?? []);
		$ids = $entityIds;
		$data = new ExclusionBatchPreparedData([
			'hash' => 'pending',
			'gridId' => $params['gridId'],
			'entityTypeId' => $entityTypeId,
			'filter' => $query->filter,
			'ownerId' => $userId,
			'mode' => $params['mode'],
			'maxExclusionId' => $this->isAvailable($entityTypeId, $userId)
				? $this->repository->getMaxId($entityTypeId) : 0,
			'requestId' => $params['requestId'],
			'entityIds' => $ids,
		]);

		return $data;
	}

	public function count(PreparedData $data): int
	{
		return $this->remainingCount($this->batchData($data), 0);
	}

	public function countStep(PreparedData $data, Progress $progress): bool
	{
		$cursor = $progress->handlerState['prepareCursor'] ?? 0;
		$page = $this->scan($this->batchData($data), $cursor, ExclusionSelection::MAX_SCAN_SIZE);
		if ($page['hasMore'] && $page['nextScanId'] <= $cursor)
		{
			throw new \LogicException('The preparation cursor must advance');
		}
		$progress->totalCount = ($progress->totalCount ?? 0) + count($page['entityIds']);
		$progress->handlerState['prepareCursor'] = $page['nextScanId'];
		$progress->handlerState['preparationComplete'] = !$page['hasMore'];

		return !$page['hasMore'];
	}

	public function fetch(PreparedData $data, Progress $progress, int $limit): array
	{
		$data = $this->batchData($data);
		$page = $this->scan($data, $progress->handlerState['scanCursor'] ?? 0, $limit);

		return [
			'items' => $this->itemsForIds($data, $page['entityIds']),
			'hasMore' => $page['hasMore'],
			'nextScanId' => $page['nextScanId'],
		];
	}

	public function process(Item $item, PreparedData $data): Result
	{
		$data = $this->batchData($data);

		return $this->restore($data, $item->getId());
	}

	public function processBatch(array $items, PreparedData $data): array
	{
		$data = $this->batchData($data);
		$entityIds = array_map(static fn(Item $item): int => $item->getId(), $items);

		return $this->restorer->restoreMany(
			$data->ownerId,
			$data->entityTypeId,
			$entityIds,
			$data->maxExclusionId,
		);
	}

	public function validate(PreparedData $data, int $userId): Result
	{
		if (
			!$data instanceof ExclusionBatchPreparedData || $data->ownerId !== $userId
			|| !$this->isAvailable($data->entityTypeId, $userId)
		)
		{
			return (new Result())->addError(new Error(
				ErrorCode::getGeneralError()->getMessage(), 'DUPLICATE_SEARCH_RESTRICTED',
			));
		}

		return new Result();
	}

	public function sanitizeResponse(PreparedData $data, Progress $progress, string $status): array
	{
		$data = $this->batchData($data);
		$available = $this->isAvailable($data->entityTypeId, $data->ownerId);
		$summaryKey = $progress->sequence . ':' . $status;
		if (($progress->handlerState['summaryKey'] ?? null) !== $summaryKey)
		{
			$preparedCount = $progress->totalCount ?? 0;
			$isTerminal = in_array($status, ['COMPLETED', 'STOPPED', 'ERROR'], true);
			$remaining = max($preparedCount - $progress->processedCount, 0);
			$preparationComplete = $progress->handlerState['preparationComplete'] ?? true;
			$remainingIsEstimated = !$preparationComplete || ($isTerminal && ($status !== 'COMPLETED' || $remaining > 0));
			$progress->handlerState['summaryKey'] = $summaryKey;
			$progress->handlerState['summary'] = [
				'processedItems' => $progress->processedCount,
				'totalItems' => max($preparedCount, $progress->processedCount),
				'preparedCount' => $preparedCount,
				'succeededCount' => $progress->succeededCount,
				'failedCount' => $progress->failedCount,
				'unprocessedCount' => $remaining,
				'eligibleRemainingCount' => $status === 'COMPLETED' ? 0 : $remaining,
				'selectionChanged' => $isTerminal && ($remainingIsEstimated || $preparedCount !== $progress->processedCount),
				'remainingIsEstimated' => $remainingIsEstimated,
				'preparationComplete' => $preparationComplete,
			];
		}

		return [
			'hash' => $data->hash,
			'status' => $status,
			'errors' => $available ? $this->sanitizeErrors($data, $progress->operationErrors) : [],
		] + $progress->handlerState['summary'];
	}

	protected function isAvailable(int $typeId, int $userId): bool
	{
		return $this->schema->isTypeAvailable($typeId) && $this->access->typeExists($typeId)
			&& $this->access->isToolAvailable() && $this->access->canRead($userId, $typeId)
			&& $this->availability->isAvailable($typeId, $userId)
		;
	}

	private function normalizePositiveInteger(mixed $value): ?int
	{
		if (is_int($value))
		{
			return $value > 0 ? $value : null;
		}
		if (!is_string($value) || preg_match('/^[1-9][0-9]*$/D', $value) !== 1)
		{
			return null;
		}
		$integer = (int)$value;

		return (string)$integer === $value ? $integer : null;
	}

	private function normalizeEntityIds(mixed $entityIds): ?array
	{
		if (!is_array($entityIds) || !array_is_list($entityIds))
		{
			return null;
		}
		$normalized = [];
		foreach ($entityIds as $entityId)
		{
			$id = $this->normalizePositiveInteger($entityId);
			if ($id === null)
			{
				return null;
			}
			$normalized[] = $id;
		}

		return count($normalized) <= 100 && count($normalized) === count(array_unique($normalized))
			? $normalized
			: null;
	}

	protected function scan(ExclusionBatchPreparedData $data, int $afterId, int $limit): array
	{
		return $this->selection->scan(
			$data->ownerId, $data->entityTypeId, $data->filter->filter, $afterId, $limit,
			$data->maxExclusionId, $data->mode === 'page' ? $data->entityIds : null,
		);
	}

	protected function itemsForIds(ExclusionBatchPreparedData $data, array $ids): array
	{
		return $ids === [] ? [] : Container::getInstance()->getFactory($data->entityTypeId)->getItems([
			'select' => [Item::FIELD_NAME_ID], 'filter' => ['@ID' => $ids], 'order' => ['ID' => 'ASC'],
		]);
	}

	protected function restore(ExclusionBatchPreparedData $data, int $entityId): Result
	{
		return $this->restorer->restore($data->ownerId, $data->entityTypeId, $entityId, $data->maxExclusionId);
	}

	protected function errorDetails(ExclusionBatchPreparedData $data, array $ids): array
	{
		if ($ids === [])
		{
			return [];
		}
		$items = Container::getInstance()->getFactory($data->entityTypeId)->getItemsFilteredByPermissions([
			'select' => [Item::FIELD_NAME_ID, Item::FIELD_NAME_TITLE], 'filter' => ['@ID' => $ids],
		], $data->ownerId, UserPermissions::OPERATION_READ);
		$details = [];
		foreach ($items as $item)
		{
			$url = Container::getInstance()->getRouter()->getItemDetailUrl($data->entityTypeId, $item->getId());
			$details[$item->getId()] = [
				'entityId' => $item->getId(), 'title' => (string)$item->getHeading(), 'detailUrl' => $url?->getUri() ?? '',
			];
		}

		return $details;
	}

	private function sanitizeErrors(ExclusionBatchPreparedData $data, array $errors): array
	{
		$details = $this->errorDetails($data, array_column($errors, 'entityId'));
		$result = [];
		foreach ($errors as $error)
		{
			$code = in_array($error['code'], ['EXCLUSION_CHANGED', 'DUPLICATE_SEARCH_ACCESS_DENIED'], true)
				? $error['code'] : 'EXCLUSION_OPERATION_FAILED';
			$result[] = [
				'code' => $code, 'message' => ErrorCode::getGeneralError()->getMessage(),
			] + ($details[$error['entityId']] ?? []);
		}

		return $result;
	}

	private function remainingCount(ExclusionBatchPreparedData $data, int $cursor): int
	{
		$count = 0;
		do
		{
			$page = $this->scan($data, $cursor, ExclusionSelection::MAX_SCAN_SIZE);
			$count += count($page['entityIds']);
			$cursor = $page['nextScanId'];
		}
		while ($page['hasMore']);

		return $count;
	}

	private function batchData(PreparedData $data): ExclusionBatchPreparedData
	{
		if (!$data instanceof ExclusionBatchPreparedData)
		{
			throw new \InvalidArgumentException('INVALID_ARGUMENT');
		}

		return $data;
	}
}
