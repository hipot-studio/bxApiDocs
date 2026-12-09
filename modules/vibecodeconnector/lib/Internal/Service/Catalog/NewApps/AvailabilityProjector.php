<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Service\Catalog\NewApps;

use Bitrix\Main\Type\DateTime;
use Bitrix\Main\UserTable;
use Bitrix\Vibecodeconnector\Internal\Entity\Catalog\CatalogItem;
use Bitrix\Vibecodeconnector\Internal\Entity\Catalog\CatalogItemAccessType;
use Bitrix\Vibecodeconnector\Internal\Entity\Catalog\CatalogItemType;
use Bitrix\Vibecodeconnector\Internal\Integration\HumanResources\StructureGate;
use Bitrix\Vibecodeconnector\Internal\Integration\Main\AccessCodes;
use Bitrix\Vibecodeconnector\Internal\Integration\Main\AudienceCodeSet;
use Bitrix\Vibecodeconnector\Internal\Model\Catalog\CatalogItemTable;
use Bitrix\Vibecodeconnector\Internal\Repository\Catalog\AccessRepository;
use Bitrix\Vibecodeconnector\Internal\Repository\Catalog\AvailabilityRepository;
use Bitrix\Vibecodeconnector\Internal\Repository\Catalog\CatalogItemFilter;
use Bitrix\Vibecodeconnector\Internal\Repository\Catalog\CatalogItemPager;
use Bitrix\Vibecodeconnector\Internal\Repository\Catalog\CatalogItemRepository;

class AvailabilityProjector
{
	private const BATCH_SIZE = 200;

	private readonly \Closure $nowProvider;

	public function __construct(
		private readonly AvailabilityRepository $availability = new AvailabilityRepository(),
		private readonly CatalogItemRepository $items = new CatalogItemRepository(),
		private readonly AccessRepository $access = new AccessRepository(),
		private readonly AccessCodes $accessCodes = new AccessCodes(),
		private readonly StructureGate $structureGate = new StructureGate(),
		private readonly NewAppsCountCache $newAppsCountCache = new NewAppsCountCache(),
		?\Closure $nowProvider = null,
	)
	{
		$this->nowProvider = $nowProvider ?? static fn(): int => time();
	}

	/** @return int|null the next audience cursor, null after the last page */
	public function projectItemPage(int $itemId, int $afterId, int $maxId): ?int
	{
		$item = $this->items->getById($itemId);
		if ($item === null)
		{
			return null;
		}

		[$userIds, $nextAfterId] = $this->resolveItemAudiencePage($item, $afterId, $maxId);
		$this->availability->recordAvailability($itemId, $userIds, $this->processedAt());
		$this->newAppsCountCache->forgetMany($userIds);

		return $nextAfterId;
	}

	/**
	 * Owners are left out: an own item is never new for its owner.
	 * Continuation follows the enumerated page, not the filtered one: the active real user filter
	 * must not end paging early.
	 *
	 * @return array{0: int[], 1: int|null} user IDs of the page and the cursor of the next page
	 */
	private function resolveItemAudiencePage(CatalogItem $item, int $afterId, int $maxId): array
	{
		$accessType = $item->getAccessType();
		if ($accessType === CatalogItemAccessType::Private)
		{
			return [[], null];
		}

		$codes = $accessType === CatalogItemAccessType::ACL
			? $this->access->getCodesForItem((int)$item->getId())
			: [];
		if ($accessType === CatalogItemAccessType::Public || AccessCodes::grantsEveryone($codes))
		{
			$userIds = $this->loadActiveUserIds($afterId, $maxId);
			$nextAfterId = count($userIds) === self::BATCH_SIZE ? $userIds[array_key_last($userIds)] : null;

			return [$userIds, $nextAfterId];
		}

		$this->assertStructureAvailableFor($codes);
		$candidates = $this->accessCodes->getUserIdsByCodes($codes, self::BATCH_SIZE, $afterId);
		$nextAfterId = null;
		if (count($candidates) === self::BATCH_SIZE)
		{
			$lastCandidate = $candidates[array_key_last($candidates)];
			if ($lastCandidate < $maxId)
			{
				$nextAfterId = $lastCandidate;
			}
		}

		return [$this->filterActiveUserIds($candidates, $afterId, $maxId), $nextAfterId];
	}

	/**
	 * @param DateTime|null $recordedAt the date to record instead of the processing time, for the history fill
	 *
	 * @return int|null the cursor of the next page, null after the last one
	 */
	public function projectUserPage(int $userId, int $afterId, int $maxId, ?DateTime $recordedAt = null): ?int
	{
		if (!$this->isActiveUser($userId))
		{
			return null;
		}

		$rows = CatalogItemTable::query()
			->setSelect(['ID'])
			->where('ID', '>', $afterId)
			->where('ID', '<=', $maxId)
			->setOrder(['ID' => 'ASC'])
			->setLimit(self::BATCH_SIZE)
			->fetchAll()
		;
		$itemIds = array_map(static fn (array $row): int => (int)$row['ID'], $rows);

		if ($itemIds !== [])
		{
			$this->availability->recordUserAvailability(
				$userId,
				$this->filterItemIdsVisibleToUser($userId, $itemIds),
				$recordedAt ?? $this->processedAt(),
			);
			$this->newAppsCountCache->forget($userId);
		}

		return count($itemIds) === self::BATCH_SIZE ? $itemIds[array_key_last($itemIds)] : null;
	}

	/**
	 * @param int[] $itemIds
	 *
	 * @return int[]
	 */
	private function filterItemIdsVisibleToUser(int $userId, array $itemIds): array
	{
		if ($itemIds === [])
		{
			return [];
		}

		$filter = (new CatalogItemFilter())
			->ids($itemIds)
			->type(CatalogItemType::Application)
		;
		$items = $this->items->getList($filter, pager: new CatalogItemPager(limit: count($itemIds)))->toArray();

		$aclItemIds = [];
		foreach ($items as $item)
		{
			if ($item->getAccessType() === CatalogItemAccessType::ACL)
			{
				$aclItemIds[] = (int)$item->getId();
			}
		}
		$codesByItem = $this->access->getCodesByItemIds($aclItemIds);

		$decisionsByCodes = [];
		$visibleIds = [];
		foreach ($items as $item)
		{
			$itemId = (int)$item->getId();
			$accessType = $item->getAccessType();
			if ($accessType === CatalogItemAccessType::Public)
			{
				$visibleIds[] = $itemId;

				continue;
			}
			if ($accessType !== CatalogItemAccessType::ACL)
			{
				continue;
			}

			$codes = array_values(array_unique($codesByItem[$itemId] ?? []));
			sort($codes);
			$signature = implode(',', $codes);
			$decisionsByCodes[$signature] ??= $this->userHoldsAnyCode($userId, $codes);
			if ($decisionsByCodes[$signature])
			{
				$visibleIds[] = $itemId;
			}
		}

		return $visibleIds;
	}

	/**
	 * @param string[] $codes
	 */
	private function userHoldsAnyCode(int $userId, array $codes): bool
	{
		if ($codes === [])
		{
			return false;
		}

		$this->assertStructureAvailableFor($codes);
		$holders = $this->accessCodes->resolveCodeHolders([$userId], $codes)->holders;

		return in_array($userId, $holders, true);
	}

	/**
	 * Without the structure a department code resolves to nobody, which would lose availability silently;
	 * failing lets the messenger retry the message later.
	 *
	 * @param string[] $codes
	 */
	private function assertStructureAvailableFor(array $codes): void
	{
		if (AudienceCodeSet::fromCodes($codes)->namesNoStructure())
		{
			return;
		}
		if (!$this->structureGate->isAvailable())
		{
			throw new \RuntimeException('The company structure is unavailable to resolve department access codes.');
		}
	}

	/**
	 * @return int[]
	 */
	private function loadActiveUserIds(int $afterId, int $maxId): array
	{
		$rows = UserTable::query()
			->setSelect(['ID'])
			->where('ACTIVE', 'Y')
			->where('IS_REAL_USER', 'Y')
			->where('ID', '>', $afterId)
			->where('ID', '<=', $maxId)
			->setOrder(['ID' => 'ASC'])
			->setLimit(self::BATCH_SIZE)
			->fetchAll()
		;

		return array_map(static fn (array $row): int => (int)$row['ID'], $rows);
	}

	private function isActiveUser(int $userId): bool
	{
		$row = UserTable::query()
			->setSelect(['ID'])
			->where('ID', $userId)
			->where('ACTIVE', 'Y')
			->where('IS_REAL_USER', 'Y')
			->fetch()
		;

		return $row !== false;
	}

	/**
	 * @param int[] $userIds
	 *
	 * @return int[]
	 */
	private function filterActiveUserIds(array $userIds, int $afterId, int $maxId): array
	{
		$userIds = array_values(array_unique(array_filter(
			$userIds,
			static fn (int $userId): bool => $userId > $afterId && $userId <= $maxId,
		)));
		if ($userIds === [])
		{
			return [];
		}

		$rows = UserTable::query()
			->setSelect(['ID'])
			->where('ACTIVE', 'Y')
			->where('IS_REAL_USER', 'Y')
			->whereIn('ID', $userIds)
			->setOrder(['ID' => 'ASC'])
			->fetchAll()
		;

		return array_map(static fn (array $row): int => (int)$row['ID'], $rows);
	}

	/**
	 * Live pages record when they are processed, not when they were queued: the audience is read
	 * after the change was committed, so the date is never earlier than the access itself.
	 */
	private function processedAt(): DateTime
	{
		return DateTime::createFromTimestamp(($this->nowProvider)());
	}

}
