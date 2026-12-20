<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Public\Provider;

use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Type\DateTime;
use Bitrix\Vibecodeconnector\Internal\Entity\Catalog\CatalogItem as InternalCatalogItem;
use Bitrix\Vibecodeconnector\Internal\Entity\Catalog\CatalogItemAccessType;
use Bitrix\Vibecodeconnector\Internal\Entity\Catalog\CatalogItemForUser;
use Bitrix\Vibecodeconnector\Internal\Entity\Catalog\CatalogItemType;
use Bitrix\Vibecodeconnector\Internal\Entity\Catalog\CatalogListState;
use Bitrix\Vibecodeconnector\Internal\Integration\Main\AccessCodes;
use Bitrix\Vibecodeconnector\Internal\Integration\Main\IconStorageService;
use Bitrix\Vibecodeconnector\Internal\Integration\Main\PortalUserProvider;
use Bitrix\Vibecodeconnector\Internal\Integration\Main\UserCodeResult;
use Bitrix\Vibecodeconnector\Internal\Integration\Main\UserNameResolver;
use Bitrix\Vibecodeconnector\Internal\Integration\Intranet\IntranetGate;
use Bitrix\Vibecodeconnector\Internal\Integration\Ui\EntitySelector\AppProvider;
use Bitrix\Vibecodeconnector\Internal\Repository\Catalog\CatalogItemFilter;
use Bitrix\Vibecodeconnector\Internal\Repository\Catalog\CatalogItemPager;
use Bitrix\Vibecodeconnector\Internal\Repository\Catalog\CatalogItemRepository;
use Bitrix\Vibecodeconnector\Internal\Repository\Catalog\CatalogItemSort;
use Bitrix\Vibecodeconnector\Internal\Repository\Catalog\ReactionRepository;
use Bitrix\Vibecodeconnector\Internal\Repository\SortDirection;
use Bitrix\Vibecodeconnector\Internal\Service\Auth\CloudSharedVerifier;
use Bitrix\Vibecodeconnector\Internal\Service\Catalog\Discovery\DiscoveryService;
use Bitrix\Vibecodeconnector\Internal\Service\Catalog\AppChat\AppChatOwnerFlagsResolver;
use Bitrix\Vibecodeconnector\Internal\Service\Catalog\NewApps\NewAppsCountCache;
use Bitrix\Vibecodeconnector\Public\Dto\Catalog\AppFilter;
use Bitrix\Vibecodeconnector\Public\Dto\CatalogItem;
use Bitrix\Vibecodeconnector\Public\Dto\CatalogItemCollection;

final class CatalogProvider
{
	public const REFUSAL_USER_INACTIVE = 'USER_INACTIVE';
	public const REFUSAL_APP_INACCESSIBLE = 'APP_INACCESSIBLE';

	public function __construct(
		private readonly CatalogItemRepository $itemRepository = new CatalogItemRepository(),
		private readonly AccessCodes $accessCodes = new AccessCodes(),
		private readonly IconStorageService $iconStorage = new IconStorageService(),
		private readonly UserNameResolver $userNameResolver = new UserNameResolver(),
		private readonly NewAppsCountCache $countCache = new NewAppsCountCache(),
		private readonly IntranetGate $intranetGate = new IntranetGate(),
		private readonly AppChatOwnerFlagsResolver $appChatOwnerFlags = new AppChatOwnerFlagsResolver(),
		private readonly CloudSharedVerifier $cloudSlot = new CloudSharedVerifier(),
		private readonly PortalUserProvider $users = new PortalUserProvider(),
	) {}

	/**
	 * @param int|null $firstPageLimit null returns the overview alone; a limit adds the first pages of the start tab,
	 *                                 the same pages and cursors catalogSelection() serves without a total
	 * @param int|null $viewerId the user whose own reactions are shown, when not $userId (the admin preview)
	 * @return array{
	 *     counts: array<string, int>,
	 *     newCounts: array<string, int>,
	 *     shelves: list<array{key: string, count: int}>,
	 *     defaultTab: string,
	 *     firstPages?: array<string, array{items: CatalogItemCollection, nextCursor: ?string, total: null}>,
	 * }
	 */
	public function catalogOverview(int $userId, ?int $firstPageLimit = null, ?int $viewerId = null): array
	{
		$codeResult = $this->accessCodes->getUserCodeResult($userId);
		$userCodes = $codeResult->codes;
		$newAppCount = $this->countCache->rememberConditional(
			$userId,
			fn (): array => $this->computeNewAppsCount($userId, $codeResult),
		);
		// one moment for the counts and the pages: a shelf counted as non-empty is paged by the same clock
		$discovery = new DiscoveryService($this->itemRepository, now: new DateTime());
		$overview = $discovery->overview($userId, $userCodes, $newAppCount);
		if ($firstPageLimit === null)
		{
			return $overview;
		}

		$overview['firstPages'] = array_map(
			fn(array $page): array => $this->hydrateSelectionPage($userId, $userCodes, $page, $viewerId),
			$discovery->startTabPages($userId, $userCodes, $overview, $firstPageLimit),
		);

		return $overview;
	}

	/**
	 * @param bool $withTotal false skips counting the selection, and total is null
	 * @param int|null $viewerId the user whose own reactions are shown, when not $userId (the admin preview)
	 * @return array{items: CatalogItemCollection, nextCursor: ?string, total: ?int}
	 */
	public function catalogSelection(
		int $userId,
		string $selection,
		?string $query = null,
		?string $cursor = null,
		int $limit = 20,
		bool $withTotal = true,
		?int $viewerId = null,
	): array
	{
		$userCodes = $this->accessCodes->getUserCodes($userId);
		$result = (new DiscoveryService($this->itemRepository))->selection(
			$userId,
			$userCodes,
			$selection,
			$query,
			$cursor,
			$limit,
			$withTotal,
		);

		return $this->hydrateSelectionPage($userId, $userCodes, $result, $viewerId);
	}

	/**
	 * @param array{items: CatalogItemForUser[], nextCursor: ?string, total: ?int, usage: array<int, int>} $page
	 * @return array{items: CatalogItemCollection, nextCursor: ?string, total: ?int}
	 */
	private function hydrateSelectionPage(int $userId, array $userCodes, array $page, ?int $viewerId): array
	{
		$ids = $this->pageItemIds($page['items'], null);
		$newIds = $this->itemRepository->getNewAppItemIds($userId, $userCodes, $ids);
		$page['items'] = $this->toCollection(
			$page['items'],
			$userId,
			$userCodes,
			$newIds,
			$page['usage'],
			$viewerId,
		);
		unset($page['usage']);

		return $page;
	}

	/**
	 * @param int|null $pageSize How many of the fetched items are actually served; the extra
	 *                           item callers fetch to detect the next page is left out of the novelty lookup.
	 */
	public function listAccessibleToUser(
		int $userId,
		?string $query = null,
		int $offset = 0,
		int $limit = 20,
		CatalogListState $state = CatalogListState::All,
		?int $pageSize = null,
		?AppFilter $appFilter = null,
	): CatalogItemCollection
	{
		$userCodes = $this->accessCodes->getUserCodes($userId);

		if ($state === CatalogListState::New)
		{
			return $this->listNewApps(
				userId: $userId,
				userCodes: $userCodes,
				query: $query,
				offset: $offset,
				limit: $limit,
				pageSize: $pageSize,
			);
		}

		$filter = (new CatalogItemFilter())
			->accessibleToUser($userId, $userCodes)
			->type(CatalogItemType::Application)
			->query($query)
			->hiddenState($state->hiddenPredicate())
			->favoriteState($state->favoritePredicate())
			->appsOnly(
				$appFilter?->catalogItemIds,
				$appFilter !== null && $this->cloudSlot->isSlotAvailable(),
			)
			->withExternalApi($appFilter?->requiresExternalApi ?? false)
		;

		$views = iterator_to_array($this->itemRepository->getListForUser(
			$userId,
			$filter,
			$this->pinAwareSort(),
			new CatalogItemPager($offset, $limit),
		));

		// Novelty is resolved for the page only, so the probe item the caller asks beyond the
		// page size always comes back with isNew = false. That is safe as long as the caller
		// drops it, which is what the pageSize it passes here means.
		$pageItemIds = $this->pageItemIds($views, $pageSize);
		$newAppItemIds = $this->itemRepository->getNewAppItemIds($userId, $userCodes, $pageItemIds);

		$collection = $this->toCollection($views, $userId, $userCodes, $newAppItemIds);

		return $collection;
	}

	/**
	 * @param string[] $userCodes
	 */
	private function listNewApps(
		int $userId,
		array $userCodes,
		?string $query,
		int $offset,
		int $limit,
		?int $pageSize,
	): CatalogItemCollection {
		$filter = (new CatalogItemFilter())
			->accessibleToUser($userId, $userCodes)
			->type(CatalogItemType::Application)
			->ownerUserNotId($userId)
			->hiddenState(false)
			->query($query)
		;

		$views = iterator_to_array($this->itemRepository->getNewAppListForUser(
			$userId,
			$userCodes,
			$filter,
			$this->pinAwareSort(),
			new CatalogItemPager($offset, $limit),
		));

		$pageItemIds = $this->pageItemIds($views, $pageSize);

		$collection = $this->toCollection($views, $userId, $userCodes, $pageItemIds);

		return $collection;
	}

	/**
	 * @param CatalogItemForUser[] $views
	 * @return int[]
	 */
	private function pageItemIds(array $views, ?int $pageSize): array
	{
		if ($pageSize !== null && count($views) > $pageSize)
		{
			$views = array_slice($views, 0, $pageSize);
		}

		return array_map(
			static fn(CatalogItemForUser $view): int => (int)$view->item->getId(),
			$views,
		);
	}

	public function countNewAppsForUser(int $userId, bool $useCache = true): int
	{
		$compute = fn (): array => $this->computeNewAppsCount($userId);

		return $useCache ? $this->countCache->rememberConditional($userId, $compute) : $compute()['count'];
	}

	public function forgetNewAppsCount(int $userId): void
	{
		$this->countCache->forget($userId);
	}

	private function computeNewAppsCount(int $userId, ?UserCodeResult $result = null): array
	{
		$result ??= $this->accessCodes->getUserCodeResult($userId);

		return [
			'count' => $this->itemRepository->getNewAppCount($userId, $result->codes),
			'cacheable' => !$result->degraded,
		];
	}

	public function listDiscoverableToUser(int $userId, ?string $query = null, int $offset = 0, int $limit = 20): CatalogItemCollection
	{
		$userCodes = $this->accessCodes->getUserCodes($userId);
		$filter = (new CatalogItemFilter())
			->accessType(CatalogItemAccessType::ACL)
			->ownerUserNotId($userId)
			->notGrantedTo($userCodes)
			->query($query)
		;

		$views = $this->itemRepository->getListForUser(
			$userId,
			$filter,
			(new CatalogItemSort())->byCreatedAt(),
			new CatalogItemPager($offset, $limit),
		);

		return $this->toCollection($views, $userId, $userCodes);
	}

	public function listNonPrivate(int $userId, ?string $query = null, int $offset = 0, int $limit = 20): CatalogItemCollection
	{
		$userCodes = $this->accessCodes->getUserCodes($userId);
		$filter = (new CatalogItemFilter())
			->accessibleToUser($userId, $userCodes)
			->accessTypeNot(CatalogItemAccessType::Private)
			->query($query)
		;

		$views = $this->itemRepository->getListForUser(
			$userId,
			$filter,
			$this->pinAwareSort(),
			new CatalogItemPager($offset, $limit),
		);

		return $this->toCollection($views, $userId, $userCodes);
	}

	public function isEmptyForUser(int $userId): bool
	{
		return $this->listAccessibleToUser($userId, null, 0, 1)->isEmpty();
	}

	public function isAppAccessible(int $appId, int $userId, bool $requiresExternalApi = false): bool
	{
		return $appId > 0
			&& !$this->listAccessibleToUser($userId, appFilter: new AppFilter([$appId], $requiresExternalApi))
				->isEmpty()
		;
	}

	/**
	 * @return string|null null when the user is active and the solution is open to him, its external API not required
	 */
	public function getAppAccessRefusal(int $appId, int $userId): ?string
	{
		if (!$this->users->isActive($userId))
		{
			return self::REFUSAL_USER_INACTIVE;
		}

		return $this->isAppAccessible($appId, $userId) ? null : self::REFUSAL_APP_INACCESSIBLE;
	}

	public function getAiAppOptions(int $userId, bool $requiresExternalApi = false): array
	{
		$options = [];
		$offset = 0;
		do
		{
			$apps = $this->listAccessibleToUser(
				$userId,
				offset: $offset,
				limit: CatalogItemPager::MAX_LIMIT,
				appFilter: new AppFilter(requiresExternalApi: $requiresExternalApi),
			);
			foreach ($apps as $app)
			{
				$options[] = ['id' => (string)$app->id, 'name' => $app->title];
			}
			$offset += CatalogItemPager::MAX_LIMIT;
		}
		while ($apps->count() === CatalogItemPager::MAX_LIMIT);

		return $options;
	}

	public function getAppSelectorSettings(bool $requiresExternalApi = false): array
	{
		$entity = [
			'id' => AppProvider::ENTITY_ID,
			'dynamicLoad' => true,
			'dynamicSearch' => true,
			'searchable' => true,
		];
		if ($requiresExternalApi)
		{
			$entity['options'] = [AppProvider::OPTION_REQUIRES_EXTERNAL_API => true];
		}

		return [
			'entity' => $entity,
			'enableSearch' => true,
			'dialogOptions' => ['context' => AppProvider::DIALOG_CONTEXT],
		];
	}

	private function pinAwareSort(): CatalogItemSort
	{
		return (new CatalogItemSort())
			->byPinned()
			->byPinnedAt()
			->byOwnedByUser()
			->byLastOpened()
			->byLastOpenedAt()
			->byCreatedAt()
			->byId(SortDirection::Desc)
		;
	}

	/**
	 * @param iterable<CatalogItemForUser> $views
	 * @param int[] $newAppItemIds
	 * @param array<int, int> $usage usage count by item ID
	 * @param int|null $viewerId the user whose own reactions are shown, $userId by default
	 */
	private function toCollection(
		iterable $views,
		int $userId,
		array $userCodes,
		array $newAppItemIds = [],
		array $usage = [],
		?int $viewerId = null,
	): CatalogItemCollection
	{
		$views = is_array($views) ? $views : iterator_to_array($views);

		$ownerIds = array_map(
			static fn(CatalogItemForUser $view): int => $view->item->getOwnerId(),
			$views,
		);
		$ownerNames = $this->userNameResolver->resolveMany($ownerIds);

		$reactions = (new ReactionRepository())->getStates($this->pageItemIds($views, null), $viewerId ?? $userId);
		$iconUrls = $this->resolveIconUrls($views);
		$newAppItemIdSet = array_flip($newAppItemIds);
		$grantedAclItemIdSet = $this->resolveGrantedAclItemIds($views, $userCodes);
		$isEmployee = $this->intranetGate->isIntranet($userId);
		$ownAppChatFlags = $isEmployee
			? $this->appChatOwnerFlags->resolve(
				array_map(static fn(CatalogItemForUser $view): InternalCatalogItem => $view->item, $views),
				$userId,
			)
			: [];

		$dtos = [];
		foreach ($views as $view)
		{
			$ownerId = $view->item->getOwnerId();
			$iconFileId = $view->item->getIconFileId();
			$iconUrl = $iconFileId !== null ? ($iconUrls[$iconFileId] ?? null) : null;
			$isNew = isset($newAppItemIdSet[$view->item->getId()]);
			$appChatAccessible = $this->isAppChatAccessible(
				$view,
				$userId,
				$grantedAclItemIdSet,
				$isEmployee,
			);
			$appChatFlags = $ownAppChatFlags[(int)$view->item->getId()] ?? null;
			$dtos[] = $this->toDto(
				$view,
				$ownerNames[$ownerId] ?? null,
				$iconUrl,
				$isNew,
				$appChatAccessible,
				$usage[$view->item->getId()] ?? 0,
				$reactions[$view->item->getId()]['reactionCount'] ?? 0,
				$reactions[$view->item->getId()]['isReacted'] ?? false,
				$appChatFlags['creatable'] ?? false,
				$appChatFlags['writingAllowed'] ?? null,
			);
		}

		return new CatalogItemCollection(...$dtos);
	}

	private function resolveGrantedAclItemIds(array $views, array $userCodes): array
	{
		$aclItemIds = [];
		foreach ($views as $view)
		{
			if ($view->item->getAccessType() === CatalogItemAccessType::ACL)
			{
				$aclItemIds[] = (int)$view->item->getId();
			}
		}

		return array_fill_keys($this->itemRepository->filterGrantedItemIds($aclItemIds, $userCodes), true);
	}

	private function isAppChatAccessible(
		CatalogItemForUser $view,
		int $userId,
		array $grantedAclItemIdSet,
		bool $isEmployee,
	): bool
	{
		$item = $view->item;
		if (!$isEmployee || $item->getAppChatId() === null)
		{
			return false;
		}

		if ($item->getOwnerId() === $userId)
		{
			return true;
		}

		return match ($item->getAccessType())
		{
			CatalogItemAccessType::Public => true,
			CatalogItemAccessType::ACL => isset($grantedAclItemIdSet[(int)$item->getId()]),
			CatalogItemAccessType::Private => false,
		};
	}

	/**
	 * Batch-resolves icon URLs for a list so serialization does not issue one
	 * b_file query per element (N+1).
	 *
	 * @param array<CatalogItemForUser> $views
	 * @return array<int, string> map of iconFileId => public URL
	 */
	private function resolveIconUrls(array $views): array
	{
		$iconFileIds = [];
		foreach ($views as $view)
		{
			$iconFileId = $view->item->getIconFileId();
			if ($iconFileId !== null)
			{
				$iconFileIds[] = $iconFileId;
			}
		}

		if ($iconFileIds === [])
		{
			return [];
		}

		return $this->iconStorage->getPublicUrls($iconFileIds);
	}

	private function resolveDescription(InternalCatalogItem $item): string
	{
		return $this->resolveDisplayDescription($item->getType(), $item->getDescription());
	}

	public function resolveDisplayDescription(CatalogItemType $type, ?string $storedDescription): string
	{
		if ($storedDescription !== null && $storedDescription !== '')
		{
			return $storedDescription;
		}

		$messageId = match ($type)
		{
			CatalogItemType::Bot => 'VIBECODECONNECTOR_CATALOG_PROVIDER_DESCRIPTION_DEFAULT_BOT',
			CatalogItemType::Application => 'VIBECODECONNECTOR_CATALOG_PROVIDER_DESCRIPTION_DEFAULT_APPLICATION',
		};

		return (string)Loc::getMessage($messageId);
	}

	private function toDto(
		CatalogItemForUser $view,
		?string $ownerName = null,
		?string $iconUrl = null,
		bool $isNew = false,
		bool $appChatAccessible = false,
		int $usageCount = 0,
		int $reactionCount = 0,
		bool $isReacted = false,
		bool $appChatCreatable = false,
		?bool $appChatWritingAllowed = null,
	): CatalogItem
	{
		$item = $view->item;
		$rawDescription = $item->getDescription();
		$isDescriptionDefault = ($rawDescription === null || $rawDescription === '');

		return new CatalogItem(
			id: (int)$item->getId(),
			kind: $item->getType()->value,
			title: $item->getTitle(),
			description: $this->resolveDescription($item),
			iconUrl: $iconUrl,
			editUrl: $item->getEditUrl(),
			viewUrl: $item->getViewUrl(),
			chatId: $item->getChatId(),
			appChatId: $item->getAppChatId(),
			externalId: $item->getExternalId(),
			ownerId: $item->getOwnerId(),
			ownerName: $ownerName,
			color: $item->getColor(),
			isPinned: $view->isPinned,
			isMine: $view->isOwnedByUser,
			createdAt: $item->getCreatedAt()?->getTimestamp(),
			accessType: $item->getAccessType()->value,
			launched: $view->isLastOpened,
			appChatAccessible: $appChatAccessible,
			appChatCreatable: $appChatCreatable,
			appChatWritingAllowed: $appChatWritingAllowed,
			isHidden: $view->isHidden,
			isFavorite: $view->isFavorite,
			isNew: $isNew,
			isDescriptionDefault: $isDescriptionDefault,
			usageCount: $usageCount,
			reactionCount: $reactionCount,
			isReacted: $isReacted,
		);
	}
}
