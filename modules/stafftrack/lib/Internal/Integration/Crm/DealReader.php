<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Integration\Crm;

use Bitrix\Crm\V2\Public\Entity\Item\Deal;
use Bitrix\Crm\V2\Public\Entity\Item\Item;
use Bitrix\Crm\V2\Public\EntityType;
use Bitrix\Crm\V2\Public\Provider\Category\CategoryProvider;
use Bitrix\Crm\V2\Public\Provider\Category\StageProvider;
use Bitrix\Crm\V2\Public\Provider\Item\AccessMode;
use Bitrix\Crm\V2\Public\Provider\Item\DealProvider;
use Bitrix\Crm\V2\Public\Provider\Item\Param\ItemFilter;
use Bitrix\Crm\V2\Public\Provider\Item\Param\ItemSelect;
use Bitrix\Crm\V2\Public\Provider\Item\Param\ItemSort;
use Bitrix\Main\Loader;
use Bitrix\Main\Provider\Params\Pager;

/**
 * Deals of CRM and their stages, read with the CRM permissions of the user. The client fields of a deal are its
 * company and its primary contact.
 *
 * @phpstan-type StageDeal array{
 *     id: int,
 *     title: string,
 *     assignedById: int|null,
 *     companyId: int|null,
 *     contactId: int|null,
 *     stageId: string|null,
 * }
 * @phpstan-type DealOfStop array{
 *     title: string|null,
 *     assignedById: int|null,
 *     companyId: int|null,
 *     contactId: int|null,
 *     stageId: string|null,
 *     restricted: bool,
 * }
 */
class DealReader
{
	public const DEFAULT_LIMIT = 200;

	private const FIELDS = ['title', 'assignedById', 'companyId', 'stageId'];

	/**
	 * Whether the user may read deals of any category; a user who may not gets
	 * {@see \Bitrix\StaffTrack\Internal\Service\Delivery\DeliveryErrorCode::CRM_ACCESS_DENIED} (ERR-010).
	 */
	public function canReadDeals(int $userId): bool
	{
		if (!Loader::includeModule('crm'))
		{
			return false;
		}

		return CategoryProvider::forEntityType(EntityType::deal(), $userId)->getCount() > 0;
	}

	/**
	 * One page of the deals on the stages that the user can read, by identifier.
	 *
	 * @param string[] $stageIds
	 * @return list<StageDeal>
	 */
	public function onStages(int $userId, array $stageIds, int $limit = self::DEFAULT_LIMIT): array
	{
		$stageIds = array_values(array_unique(array_filter($stageIds, 'is_string')));
		if ($stageIds === [] || $limit <= 0 || !Loader::includeModule('crm'))
		{
			return [];
		}

		$items = (new DealProvider())
			->withAccessCheck($userId, AccessMode::Filter)
			->getList(
				$this->select(),
				new ItemFilter(['@stageId' => $stageIds]),
				new ItemSort(['id' => 'ASC']),
				new Pager($limit),
			)
		;

		$deals = [];
		foreach ($items as $item)
		{
			$deals[] = ['id' => (int)$item->getId()] + $this->fieldsOf($item);
		}

		/** @var list<StageDeal> $deals the deals of a Filter read are readable, so each has a title */
		return $deals;
	}

	/**
	 * Deals by identifier. A deal the user cannot read comes back as restricted, without any field; a deal that
	 * is gone does not come back.
	 *
	 * @param int[] $ids
	 * @return array<int, DealOfStop> deal id => deal
	 */
	public function byIds(int $userId, array $ids): array
	{
		$ids = array_values(array_unique(array_filter(
			array_map('intval', $ids),
			static fn (int $id): bool => $id > 0,
		)));
		if ($ids === [] || !Loader::includeModule('crm'))
		{
			return [];
		}

		$items = (new DealProvider())
			->withAccessCheck($userId, AccessMode::Restricted)
			->getByIds($ids, $this->select())
		;

		$deals = [];
		foreach ($items as $item)
		{
			$deals[(int)$item->getId()] = $item->canRead()
				? $this->fieldsOf($item) + ['restricted' => false]
				: [
					'title' => null,
					'assignedById' => null,
					'companyId' => null,
					'contactId' => null,
					'stageId' => null,
					'restricted' => true,
				]
			;
		}

		return $deals;
	}

	/**
	 * @return array<string, string> stage id => name of the stages of the deal category the user can read
	 */
	public function stageNames(int $userId, int $categoryId): array
	{
		if (!Loader::includeModule('crm'))
		{
			return [];
		}

		$names = [];
		foreach (StageProvider::forEntityType(EntityType::deal(), $userId)->getList($categoryId) as $stage)
		{
			$names[(string)$stage->getStageId()] = (string)$stage->getName();
		}

		return $names;
	}

	private function select(): ItemSelect
	{
		return (new ItemSelect(...self::FIELDS))->withContactBindings();
	}

	/**
	 * A deal whose contacts have no primary one takes the first of them.
	 *
	 * @return array{
	 *     title: string,
	 *     assignedById: int|null,
	 *     companyId: int|null,
	 *     contactId: int|null,
	 *     stageId: string|null,
	 * }
	 */
	private function fieldsOf(Item $item): array
	{
		$companyId = null;
		$contactId = null;
		$stageId = null;
		if ($item instanceof Deal)
		{
			$companyId = $item->getCompanyId() ?: null;
			$stageId = $item->getStageId();

			$bindings = $item->getContactBindings();
			if ($bindings !== null && !$bindings->isEmpty())
			{
				$primary = $bindings->getPrimary() ?? $bindings->getAll()[0];
				$contactId = $primary->getContactId() ?: null;
			}
		}

		return [
			'title' => (string)$item->getTitle(),
			'assignedById' => $item->getAssignedById() ?: null,
			'companyId' => $companyId,
			'contactId' => $contactId,
			'stageId' => $stageId,
		];
	}
}
