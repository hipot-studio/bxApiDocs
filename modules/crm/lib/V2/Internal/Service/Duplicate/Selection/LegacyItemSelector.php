<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Duplicate\Selection;

use Bitrix\Crm\Filter\RelatedEntity\GridFilterApplier;
use Bitrix\Crm\Service\Factory;
use Bitrix\Main\ArgumentException;

/**
 * The classic read path: lead, deal, contact, company, quote —
 * `\CCrmOwnerType::isUseDynamicTypeBasedApproach()` is false for all five. This is the *main* path
 * of the feature, not a fallback: phone and e-mail (the flagship scenario, `FM.PHONE` / `FM.EMAIL`)
 * exist on contact, company and lead only, and all three go through here.
 *
 * Permissions are applied by passing `['PERMS' => \CCrmPerms::GetUserPermissions($userId)]` to the
 * legacy provider directly: `ListEntity\Entity` cannot carry the option through
 * (`crm/lib/listentity/entity.php` only forwards a fixed allow-list of option keys), so this class
 * calls `GetListEx()` / `GetList()` on the provider itself.
 */
final class LegacyItemSelector implements ItemSelector
{
	public function __construct(
		private readonly Factory $factory,
		private readonly array $select,
	)
	{
	}

	public function getPortion(SelectionSnapshot $snapshot, int $userId, int $cursorId, int $limit): SelectionPage
	{
		if ($userId <= 0)
		{
			// CCrmPerms::GetUserPermissions(0) silently substitutes the current user
			// (crm/classes/general/crm_perms.php:58-61): an unknown initiator would widen the
			// selection instead of emptying it.
			return new SelectionPage([], []);
		}

		$ids = $this->fetchIds($snapshot, $userId, $cursorId, $limit);
		if ($ids === [])
		{
			return new SelectionPage([], []);
		}

		$items = $this->factory->getItems([
			'select' => $this->select,
			'filter' => ['@ID' => $ids],
			'order' => ['ID' => 'ASC'],
		]);

		$itemsById = [];
		foreach ($items as $item)
		{
			$itemsById[$item->getId()] = $item;
		}

		// Exhaustion is decided by $ids, not by $itemsById: a batch delete between fetchIds() and
		// getItems() above can empty itemsById without emptying ids, and that must not look like
		// the end of the selection to the caller.
		return new SelectionPage($ids, $itemsById);
	}

	public function count(SelectionSnapshot $snapshot, int $userId): int
	{
		if ($userId <= 0)
		{
			return 0;
		}

		[$provider, $method] = $this->resolveProvider($snapshot->entityTypeId);
		$parameters = ['filter' => $this->prepareFilter($snapshot, 0)];
		GridFilterApplier::getDefault()->apply($parameters, $snapshot->entityTypeId);

		// An empty $arGroupBy makes the legacy providers answer with a plain row count.
		return (int)$provider::$method(
			[],
			$parameters['filter'],
			[],
			false,
			[],
			['PERMS' => \CCrmPerms::GetUserPermissions($userId)],
		);
	}

	public function getItemsByIds(int $userId, array $itemIds): array
	{
		if ($userId <= 0 || $itemIds === [])
		{
			return [];
		}

		[$provider, $method] = $this->resolveProvider($this->factory->getEntityTypeId());
		$dbResult = $provider::$method(
			['ID' => 'ASC'],
			['@ID' => $itemIds],
			false,
			false,
			['ID'],
			['PERMS' => \CCrmPerms::GetUserPermissions($userId)],
		);

		$accessibleIds = [];
		while ($row = $dbResult->Fetch())
		{
			$accessibleIds[] = (int)$row['ID'];
		}

		if ($accessibleIds === [])
		{
			return [];
		}

		return $this->factory->getItems([
			'select' => $this->select,
			'filter' => ['@ID' => $accessibleIds],
			'order' => ['ID' => 'ASC'],
		]);
	}

	/** @return int[] */
	private function fetchIds(SelectionSnapshot $snapshot, int $userId, int $cursorId, int $limit): array
	{
		[$provider, $method] = $this->resolveProvider($snapshot->entityTypeId);

		$parameters = ['filter' => $this->prepareFilter($snapshot, $cursorId)];
		GridFilterApplier::getDefault()->apply($parameters, $snapshot->entityTypeId);

		// The frozen grid filter can carry a raw SQL fragment in __CONDITIONS, which only the legacy
		// provider understands; and the background pass has no session, so the initiator permissions
		// object is passed explicitly instead of being taken from the current user.
		$dbResult = $provider::$method(
			['ID' => 'ASC'],
			$parameters['filter'],
			false,
			['nTopCount' => $limit],
			['ID'],
			['PERMS' => \CCrmPerms::GetUserPermissions($userId)],
		);

		$ids = [];
		while ($row = $dbResult->Fetch())
		{
			$ids[] = (int)$row['ID'];
		}

		return $ids;
	}

	private function prepareFilter(SelectionSnapshot $snapshot, int $cursorId): array
	{
		$filter = $this->withoutIdTraps($snapshot->filter);
		if ($cursorId > 0)
		{
			$filter['>ID'] = $cursorId;
		}

		return $filter;
	}

	/**
	 * CCrmDeal::GetListEx() has two branches that answer a filter by ID with the permissions of the
	 * *current* user and then switch PERMS off entirely (crm_deal.php:997-1044). The `@ID` key means
	 * the same IN condition and reaches neither branch (main/classes/general/sqlwhere.php:61).
	 */
	private function withoutIdTraps(array $filter): array
	{
		foreach (['ID', '=ID'] as $key)
		{
			if (!isset($filter[$key]))
			{
				continue;
			}

			$ids = array_filter(array_map('intval', (array)$filter[$key]), static fn(int $id): bool => $id > 0);
			unset($filter[$key]);

			if ($ids === [])
			{
				return ['@ID' => [0]];
			}

			$filter['@ID'] = isset($filter['@ID'])
				? array_values(array_intersect($filter['@ID'], $ids))
				: array_values($ids)
			;
		}

		return $filter;
	}

	/** @return array{0: class-string, 1: string} */
	private function resolveProvider(int $entityTypeId): array
	{
		$provider = match ($entityTypeId)
		{
			\CCrmOwnerType::Lead => \CCrmLead::class,
			\CCrmOwnerType::Deal => \CCrmDeal::class,
			\CCrmOwnerType::Contact => \CCrmContact::class,
			\CCrmOwnerType::Company => \CCrmCompany::class,
			\CCrmOwnerType::Quote => \CCrmQuote::class,
			default => throw new ArgumentException('No legacy provider for entity type ' . $entityTypeId),
		};

		// CCrmQuote has GetList only (crm_quote.php:1523); the core picks the method the same way
		// (crm/lib/listentity/entity.php:98).
		return [$provider, method_exists($provider, 'getListEx') ? 'getListEx' : 'getList'];
	}
}

