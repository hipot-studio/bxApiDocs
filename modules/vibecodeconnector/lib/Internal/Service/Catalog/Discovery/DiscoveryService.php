<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Service\Catalog\Discovery;

use Bitrix\Main\AccessDeniedException;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\Security\Sign\BadSignatureException;
use Bitrix\Main\Security\Sign\Signer;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\Web\Json;
use Bitrix\Vibecodeconnector\Internal\Entity\Catalog\CatalogItemForUser;
use Bitrix\Vibecodeconnector\Internal\Entity\Catalog\CatalogItemType;
use Bitrix\Vibecodeconnector\Internal\Exception\CatalogDiscoveryException;
use Bitrix\Vibecodeconnector\Internal\Integration\HumanResources\StructureGate;
use Bitrix\Vibecodeconnector\Internal\Repository\Catalog\CatalogItemFilter;
use Bitrix\Vibecodeconnector\Internal\Repository\Catalog\CatalogItemRepository;
use Bitrix\Vibecodeconnector\Internal\Repository\Catalog\LastOpenedRepository;

final class DiscoveryService
{
	private const SELECTIONS = [
		'all', 'mine', 'favorite', 'archive', 'department', 'new', 'popular', 'search', 'search_archive',
	];
	private const SHELF_SELECTIONS = ['department', 'new', 'popular'];
	private const CURSOR_SALT = 'vibecodeconnector.catalog.discovery';

	public function __construct(
		private readonly CatalogItemRepository $repository = new CatalogItemRepository(),
		private readonly Signer $signer = new Signer(),
		private readonly LastOpenedRepository $lastOpenedRepository = new LastOpenedRepository(),
		private readonly StructureGate $structureGate = new StructureGate(),
		private readonly ?DateTime $now = null,
	) {}

	/**
	 * @param int $newAppCount new applications in All; the caller passes the badge count it keeps cached
	 */
	public function overview(int $userId, array $userCodes, int $newAppCount): array
	{
		$this->checkUser($userId);
		$counts = ['shelves' => 0];
		foreach (['all', 'mine', 'favorite', 'archive'] as $selection)
		{
			$counts[$selection] = $this->repository->countDiscoveryItems(
				$this->filter($userId, $userCodes, $selection),
			);
		}

		$shelves = [];
		$shelfCounts = $this->repository->countDiscoveryShelves(
			$this->filter($userId, $userCodes, 'all'),
			$userId,
			$this->structureGate->departmentColleaguesQuery($userId),
			$this->now ?? new DateTime(),
		);
		foreach ($shelfCounts as $key => $count)
		{
			if ($count > 0)
			{
				$shelves[] = ['key' => $key, 'count' => $count];
				$counts['shelves'] += $count;
			}
		}

		return [
			'counts' => $counts,
			'newCounts' => $this->newCounts($userId, $userCodes, $newAppCount),
			'shelves' => $shelves,
			'defaultTab' => 'all',
		];
	}

	/**
	 * New items per tab: own and hidden items are never new, so Mine and Archive stay at zero.
	 *
	 * @return array{shelves: int, all: int, mine: int, favorite: int, archive: int}
	 */
	private function newCounts(int $userId, array $userCodes, int $all): array
	{
		// All comes from the cached badge count and may lag; Favorite is fresh, so it is capped by All
		$favorite = $all > 0
			? min($all, $this->repository->countNewDiscoveryItems(
				$this->filter($userId, $userCodes, 'favorite'),
				$userId,
				$this->now ?? new DateTime(),
			))
			: 0
		;

		return ['shelves' => $all, 'all' => $all, 'mine' => 0, 'favorite' => $favorite, 'archive' => 0];
	}

	/**
	 * First pages of the start tab the overview chose: one per shelf it found non-empty, or the flat tab.
	 * Each page is the one selection() serves without a total, so its cursor keeps paging there.
	 *
	 * @param array{shelves: list<array{key: string, count: int}>, defaultTab: string} $overview
	 * @return array<string, array{items: array, nextCursor: ?string, total: null, usage: array<int, int>}>
	 */
	public function startTabPages(int $userId, array $userCodes, array $overview, int $limit): array
	{
		$selections = $overview['defaultTab'] === 'shelves'
			? array_column($overview['shelves'], 'key')
			: [$overview['defaultTab']]
		;
		$pages = [];
		foreach ($selections as $selection)
		{
			$pages[$selection] = $this->selection($userId, $userCodes, $selection, limit: $limit, withTotal: false);
		}

		return $pages;
	}

	/**
	 * @param bool $withTotal false skips counting the selection: paging relies on the cursor only
	 * @return array{items: array, nextCursor: ?string, total: ?int, usage: array<int, int>}
	 */
	public function selection(
		int $userId,
		array $userCodes,
		string $selection,
		?string $query = null,
		?string $cursor = null,
		int $limit = 20,
		bool $withTotal = true,
	): array
	{
		$this->checkUser($userId);
		if (!in_array($selection, self::SELECTIONS, true))
		{
			throw CatalogDiscoveryException::invalidSelection();
		}

		$query = trim($query ?? '');
		$limit = max(1, min(200, $limit));
		$context = hash('sha256', Json::encode([$userId, $selection, $query]));
		$position = $cursor === null ? null : $this->readCursor($cursor, $context);

		if (in_array($selection, self::SHELF_SELECTIONS, true))
		{
			return $this->shelfPage($userId, $userCodes, $selection, $position, $context, $limit, $withTotal);
		}

		$filter = $this->filter($userId, $userCodes, $selection);
		$total = $withTotal ? $this->repository->countDiscoveryItems($filter, $query) : null;
		if ($position !== null && !is_array($position['order'] ?? null))
		{
			throw CatalogDiscoveryException::invalidCursor();
		}
		$page = $this->repository->getDiscoveryItems($filter, $query, $position['order'] ?? null, $limit + 1);
		$items = $page['items']->toArray();
		$hasNext = count($items) > $limit;
		if ($hasNext)
		{
			array_pop($items);
		}
		$nextCursor = null;
		if ($hasNext)
		{
			$lastItem = $items[array_key_last($items)];
			$nextCursor = $this->signer->sign(
				base64_encode(Json::encode([
					'after' => $lastItem->item->getId(),
					'order' => $page['positions'][$lastItem->item->getId()],
					'context' => $context,
				])),
				self::CURSOR_SALT,
			);
		}

		return [
			'items' => $items,
			'nextCursor' => $nextCursor,
			'total' => $total,
			'usage' => $this->lastOpenedRepository->getUsage($this->itemIds($items), $this->now ?? new DateTime()),
		];
	}

	private function shelfPage(
		int $userId,
		array $userCodes,
		string $selection,
		?array $position,
		string $context,
		int $limit,
		bool $withTotal,
	): array
	{
		if ($position !== null && (!isset($position['rank']) || !is_int($position['rank'])))
		{
			throw CatalogDiscoveryException::invalidCursor();
		}
		$now = $this->now ?? new DateTime();
		$filter = $this->filter($userId, $userCodes, 'all');
		$departmentUsers = $this->structureGate->departmentColleaguesQuery($userId);
		$total = $withTotal
			? $this->repository->countDiscoveryShelf($filter, $userId, $departmentUsers, $now, $selection)
			: null
		;
		$data = $this->repository->getDiscoveryShelfPage(
			$filter, $userId, $departmentUsers, $now, $selection, $position, $limit + 1,
		);
		$items = $data['items']->toArray();
		$hasNext = count($items) > $limit;
		$items = array_slice($items, 0, $limit);
		$nextCursor = null;
		if ($hasNext)
		{
			$id = $items[array_key_last($items)]->item->getId();
			$nextCursor = $this->signer->sign(base64_encode(Json::encode([
				'after' => $id,
				'rank' => $data['ranks'][$id],
				'context' => $context,
			])), self::CURSOR_SALT);
		}

		return [
			'items' => $items,
			'nextCursor' => $nextCursor,
			'total' => $total,
			'usage' => array_intersect_key($data['usage'], array_flip($this->itemIds($items))),
		];
	}

	/** @param CatalogItemForUser[] $items */
	private function itemIds(array $items): array
	{
		return array_map(static fn(CatalogItemForUser $view): int => (int)$view->item->getId(), $items);
	}

	private function filter(int $userId, array $userCodes, string $selection): CatalogItemFilter
	{
		// Agents are published to the catalog as bot items; the catalog lists applications only.
		$filter = (new CatalogItemFilter())
			->accessibleToUser($userId, $userCodes)
			->type(CatalogItemType::Application)
			->userContext($userId)
			->hiddenState(in_array($selection, ['archive', 'search_archive'], true))
		;
		if ($selection === 'mine')
		{
			$filter->ownerUserId($userId);
		}
		if ($selection === 'favorite')
		{
			$filter->favoriteState(true);
		}

		return $filter;
	}

	private function readCursor(string $cursor, string $context): array
	{
		if ($cursor === '' || strlen($cursor) > 1024)
		{
			throw CatalogDiscoveryException::invalidCursor();
		}
		try
		{
			$decoded = base64_decode($this->signer->unsign($cursor, self::CURSOR_SALT), true);
			$data = $decoded === false ? null : Json::decode($decoded);
		}
		catch (BadSignatureException|ArgumentException)
		{
			throw CatalogDiscoveryException::invalidCursor();
		}
		if (
			!is_array($data)
			|| ($data['context'] ?? null) !== $context
			|| !is_int($data['after'] ?? null)
			|| $data['after'] <= 0
		)
		{
			throw CatalogDiscoveryException::invalidCursor();
		}

		return $data;
	}

	private function checkUser(int $userId): void
	{
		if ($userId <= 0)
		{
			throw new AccessDeniedException('ACCESS_DENIED');
		}
	}
}
