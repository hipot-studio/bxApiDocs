<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Integration\Crm;

use Bitrix\Crm\Format\Money;
use Bitrix\Crm\Service\Container;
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
 * @phpstan-type DealClient array{
 *     clientType: string,
 *     clientId: int,
 * }
 * @phpstan-type AddressOwners array{
 *     contactId: int|null,
 *     companyId: int|null,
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
	 * Whether the user may change the deal by the permissions of CRM; a deal that is gone may not be changed.
	 */
	public function canUpdate(int $userId, int $dealId): bool
	{
		if ($userId <= 0 || $dealId <= 0 || !Loader::includeModule('crm'))
		{
			return false;
		}

		if ((new DealProvider())->getById($dealId, ['id']) === null)
		{
			return false;
		}

		return Container::getInstance()
			->getUserPermissions($userId)
			->item()
			->canUpdate(EntityType::DEAL, $dealId)
		;
	}

	/**
	 * The client of the deal a visit keeps as its snapshot: the company of the deal, without it the primary contact
	 * (the first contact when none is primary). The deal is read without permissions: the snapshot is taken by the
	 * system for a deal the caller has already been let to.
	 *
	 * @return DealClient|null null when the deal is gone or crm is absent; a deal without a client gives the type
	 *     `''` and the identifier 0
	 */
	public function clientOf(int $dealId): ?array
	{
		if ($dealId <= 0 || !Loader::includeModule('crm'))
		{
			return null;
		}

		$item = (new DealProvider())->getById($dealId, $this->select());
		if ($item === null)
		{
			return null;
		}

		$fields = $this->fieldsOf($item);
		if ($fields['companyId'] !== null)
		{
			return ['clientType' => ClientReader::TYPE_COMPANY, 'clientId' => $fields['companyId']];
		}

		if ($fields['contactId'] !== null)
		{
			return ['clientType' => ClientReader::TYPE_CONTACT, 'clientId' => $fields['contactId']];
		}

		return ['clientType' => '', 'clientId' => 0];
	}

	/**
	 * The clients of the deal a new visit takes its address from: the primary contact (the first contact when none
	 * is primary) and the company. The deal is read without permissions, as {@see self::clientOf()}; the address
	 * itself is read with the permissions of the user.
	 *
	 * @return AddressOwners|null null when the deal is gone or crm is absent
	 */
	public function addressOwnersOf(int $dealId): ?array
	{
		if ($dealId <= 0 || !Loader::includeModule('crm'))
		{
			return null;
		}

		$item = (new DealProvider())->getById($dealId, $this->select());
		if ($item === null)
		{
			return null;
		}

		$fields = $this->fieldsOf($item);

		return ['contactId' => $fields['contactId'], 'companyId' => $fields['companyId']];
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
	 * Existing deals for issued points. Eligibility does not depend on the executor's CRM permissions.
	 *
	 * @param list<int> $ids
	 * @return array<int, true>
	 */
	public function existingIds(array $ids): array
	{
		if ($ids === [] || !Loader::includeModule('crm'))
		{
			return [];
		}

		$existing = [];
		foreach ((new DealProvider())->getByIds($ids, [Item::id]) as $item)
		{
			$existing[(int)$item->getId()] = true;
		}

		return $existing;
	}

	/** @return array{amount: float|null, formattedAmount: string|null, comment: string|null}|null */
	public function executorFields(int $actorId, int $dealId): ?array
	{
		if ($actorId <= 0 || $dealId <= 0 || !Loader::includeModule('crm'))
		{
			return null;
		}

		$deal = (new DealProvider())
			->withAccessCheck($actorId, AccessMode::Filter)
			->getById($dealId, [Item::opportunity, Item::currencyId, Item::comments])
		;
		if (!$deal instanceof Deal)
		{
			return null;
		}

		$amount = $deal->getOpportunity();
		$currency = $deal->getCurrencyId();
		$formattedAmount = null;
		if ($amount !== null && $currency !== null && $currency !== '' && Loader::includeModule('currency'))
		{
			$formattedAmount = trim(html_entity_decode(
				strip_tags(Money::format($amount, $currency)),
				ENT_QUOTES | ENT_HTML5,
				'UTF-8',
			));
		}

		return [
			'amount' => $amount,
			'formattedAmount' => $formattedAmount === '' ? null : $formattedAmount,
			'comment' => $deal->getComments(),
		];
	}

	public function detailUrl(int $dealId): ?string
	{
		if ($dealId <= 0 || !Loader::includeModule('crm'))
		{
			return null;
		}

		return Container::getInstance()->getRouter()->getItemDetailUrl(EntityType::deal()->getId(), $dealId)?->getUri();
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
