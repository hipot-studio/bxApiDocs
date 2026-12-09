<?php

declare(strict_types=1);

namespace Bitrix\Catalog\Internal\Access;

use Bitrix\Catalog\Access\AccessController;
use Bitrix\Catalog\Access\ActionDictionary;
use Bitrix\Catalog\Access\Permission\PermissionDictionary;
use Bitrix\Catalog\Config\Feature;
use Bitrix\Catalog\StoreDocumentTable;
use Bitrix\Catalog\StoreDocumentElementTable;

/** @internal Only admin/cat_store_document_{edit,list}.php */
final class StoreDocumentAdminAccess
{
	public const TOTAL_BATCH_SIZE = 500;

	private ?bool $legacy = null;
	private ?bool $fullAccessMode = null;
	private ?bool $typeFilterRestricting = null;
	private ?bool $storeFilterRestricting = null;
	private array $accessibleStores = [];

	public function __construct(private readonly AccessController $controller)
	{
	}

	public static function createForCurrentUser(): self
	{
		return new self(AccessController::getCurrent());
	}

	public function isLegacy(): bool
	{
		return $this->legacy ??= $this->controller->isLegacyAccessMode();
	}

	public function isFullAccessMode(): bool
	{
		return $this->fullAccessMode ??= $this->isLegacy() || !Feature::isAccessControllerCheckingEnabled();
	}

	public function canDoByType(string $action, string $docType): bool
	{
		return $this->controller->checkByValue(
			$action,
			$docType === StoreDocumentTable::TYPE_UNDO_RESERVE ? StoreDocumentTable::TYPE_RETURN : $docType,
		);
	}

	public function isTypeFilterRestricting(): bool
	{
		if ($this->typeFilterRestricting !== null)
		{
			return $this->typeFilterRestricting;
		}
		if ($this->isFullAccessMode() || $this->controller->isAdmin())
		{
			return $this->typeFilterRestricting = false;
		}
		foreach (PermissionDictionary::getAvailableStoreDocuments() as $type)
		{
			if (!$this->canDoByType(ActionDictionary::ACTION_STORE_DOCUMENT_VIEW, $type))
			{
				return $this->typeFilterRestricting = true;
			}
		}

		return $this->typeFilterRestricting = false;
	}

	public function isStoreFilterRestricting(): bool
	{
		return $this->storeFilterRestricting ??= !$this->isFullAccessMode()
			&& !$this->controller->checkCompleteRight(ActionDictionary::ACTION_STORE_VIEW);
	}

	public function isVisibilityRestricting(): bool
	{
		return $this->isTypeFilterRestricting() || $this->isStoreFilterRestricting();
	}

	public function isStoreAccessible(int $storeId): bool
	{
		if ($storeId <= 0 || !$this->isStoreFilterRestricting())
		{
			return true;
		}

		return $this->accessibleStores[$storeId] ??= $this->controller->checkByValue(
			ActionDictionary::ACTION_STORE_VIEW,
			(string)$storeId,
		);
	}

	public function filterAccessibleStores(array $stores): array
	{
		if (!$this->isStoreFilterRestricting())
		{
			return $stores;
		}

		return array_filter($stores, fn($id): bool => $this->isStoreAccessible((int)$id), ARRAY_FILTER_USE_KEY);
	}

	public function isRowAccessible(?int $storeFrom, ?int $storeTo): bool
	{
		return $this->isStoreAccessible($storeFrom ?? 0) && $this->isStoreAccessible($storeTo ?? 0);
	}

	public function getVisibilityConditions(): array
	{
		$conditions = [];
		if ($this->isTypeFilterRestricting())
		{
			$types = [];
			foreach (PermissionDictionary::getAvailableStoreDocuments() as $type)
			{
				if ($this->canDoByType(ActionDictionary::ACTION_STORE_DOCUMENT_VIEW, $type))
				{
					$types[] = $type;
					if ($type === StoreDocumentTable::TYPE_RETURN)
					{
						$types[] = StoreDocumentTable::TYPE_UNDO_RESERVE;
					}
				}
			}
			$conditions[] = $types === [] ? ['=ID' => null] : ['@DOC_TYPE' => $types];
		}
		if ($this->isStoreFilterRestricting())
		{
			$conditions[] = $this->controller->getEntityFilter(
				ActionDictionary::ACTION_STORE_VIEW,
				StoreDocumentTable::class,
			);
		}

		return $conditions;
	}

	public function applyVisibilityFilter(array $filter): array
	{
		$conditions = $this->getVisibilityConditions();
		if ($conditions === [])
		{
			return $filter;
		}

		return ['LOGIC' => 'AND', ...($filter === [] ? [] : [$filter]), ...$conditions];
	}

	public function filterVisibleIds(array $documentIds): array
	{
		if ($documentIds === [] || !$this->isVisibilityRestricting())
		{
			return $documentIds;
		}
		$rows = StoreDocumentTable::getList([
			'select' => ['ID'],
			'filter' => $this->applyVisibilityFilter(['@ID' => $documentIds]),
		])->fetchAll();
		$visible = array_fill_keys(array_column($rows, 'ID'), true);

		return array_values(array_filter($documentIds, static fn($id): bool => isset($visible[$id])));
	}

	public function isDocumentVisible(int $documentId): bool
	{
		return $this->filterVisibleIds([$documentId]) !== [];
	}

	public function getDocumentStoreIds(array $documentIds): array
	{
		if ($documentIds === [])
		{
			return [];
		}
		$stores = array_fill_keys($documentIds, []);
		foreach (array_chunk($documentIds, self::TOTAL_BATCH_SIZE) as $ids)
		{
			$iterator = StoreDocumentElementTable::getList([
				'select' => ['DOC_ID', 'STORE_FROM', 'STORE_TO'],
				'filter' => ['@DOC_ID' => $ids],
				'order' => ['ID' => 'ASC'],
			]);
			while ($row = $iterator->fetch())
			{
				foreach (['STORE_FROM', 'STORE_TO'] as $field)
				{
					$id = (int)$row[$field];
					if ($id > 0)
					{
						$stores[(int)$row['DOC_ID']][$id] = $id;
					}
				}
			}
		}

		return array_map('array_values', $stores);
	}

	public function checkDocuments(string $action, array $documentIds): array
	{
		$result = ['allowed' => [], 'denied' => [], 'missing' => []];
		if ($documentIds === [])
		{
			return $result;
		}
		$documents = StoreDocumentTable::getList([
			'select' => ['ID', 'DOC_TYPE'],
			'filter' => ['@ID' => $documentIds],
		])->fetchAll();
		$types = array_column($documents, 'DOC_TYPE', 'ID');
		$stores = !$this->isLegacy() && $this->isStoreFilterRestricting()
			? $this->getDocumentStoreIds(array_keys($types))
			: [];
		foreach ($documentIds as $id)
		{
			if (!isset($types[$id]))
			{
				$result['missing'][] = $id;
				continue;
			}
			$allowed = $this->isLegacy() || $this->canDoByType($action, $types[$id]);
			foreach ($stores[$id] ?? [] as $storeId)
			{
				if (!$this->isStoreAccessible($storeId))
				{
					$allowed = false;
					break;
				}
			}
			$result[$allowed ? 'allowed' : 'denied'][] = $id;
		}

		return $result;
	}

	public function canSubmitForm(array $actions, string $docType, int $documentId, array $requestRows): bool
	{
		foreach ($actions as $action)
		{
			if (!$this->canDoByType($action, $docType))
			{
				return false;
			}
		}
		if (!$this->isStoreFilterRestricting())
		{
			return true;
		}
		if ($documentId > 0)
		{
			foreach ($this->getDocumentStoreIds([$documentId])[$documentId] as $storeId)
			{
				if (!$this->isStoreAccessible($storeId))
				{
					return false;
				}
			}
		}
		foreach ($requestRows as $row)
		{
			if (!$this->isRowAccessible((int)($row['STORE_FROM'] ?? 0), (int)($row['STORE_TO'] ?? 0)))
			{
				return false;
			}
		}

		return true;
	}

	public function splitRows(array $rows): array
	{
		if (!$this->isStoreFilterRestricting())
		{
			return [$rows, []];
		}
		$accessible = [];
		$inaccessible = [];
		foreach ($rows as $row)
		{
			if ($this->isRowAccessible((int)($row['STORE_FROM'] ?? 0), (int)($row['STORE_TO'] ?? 0)))
			{
				$accessible[] = $row;
			}
			else
			{
				$inaccessible[] = $row;
			}
		}

		return [$accessible, $inaccessible];
	}

	public function loadInaccessibleRows(int $documentId): array
	{
		if (!$this->isStoreFilterRestricting())
		{
			return [];
		}
		$iterator = StoreDocumentElementTable::getList([
			'select' => ['ID', 'ELEMENT_ID', 'STORE_FROM', 'STORE_TO'],
			'filter' => ['=DOC_ID' => $documentId],
			'order' => ['ID' => 'ASC'],
		]);
		$rows = [];
		while ($row = $iterator->fetch())
		{
			if (!$this->isRowAccessible((int)$row['STORE_FROM'], (int)$row['STORE_TO']))
			{
				$rows[] = ['ID' => (int)$row['ID'], 'ELEMENT_ID' => (int)$row['ELEMENT_ID']];
			}
		}

		return $rows;
	}

	public function getPartialTotals(array $documents): array
	{
		if ($documents === [] || !$this->isStoreFilterRestricting())
		{
			return [];
		}
		$types = array_column($documents, 'DOC_TYPE', 'ID');
		$totals = [];
		$partial = [];
		foreach (array_chunk(array_keys($types), self::TOTAL_BATCH_SIZE) as $ids)
		{
			$iterator = StoreDocumentElementTable::getList([
				'select' => ['DOC_ID', 'STORE_FROM', 'STORE_TO', 'AMOUNT', 'PURCHASING_PRICE', 'BASE_PRICE'],
				'filter' => ['@DOC_ID' => $ids],
			]);
			while ($row = $iterator->fetch())
			{
				$id = (int)$row['DOC_ID'];
				if (!$this->isRowAccessible((int)$row['STORE_FROM'], (int)$row['STORE_TO']))
				{
					$partial[$id] = true;
					continue;
				}
				$price = $types[$id] === StoreDocumentTable::TYPE_SALES_ORDERS
					? $row['BASE_PRICE']
					: $row['PURCHASING_PRICE'];
				$totals[$id] = ($totals[$id] ?? 0.0) + (float)$row['AMOUNT'] * (float)$price;
			}
		}
		$result = [];
		foreach ($types as $id => $type)
		{
			if (isset($partial[$id]))
			{
				$result[$id] = $totals[$id] ?? 0.0;
			}
		}

		return $result;
	}
}
