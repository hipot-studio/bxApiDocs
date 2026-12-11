<?php

declare(strict_types=1);

namespace Bitrix\Booking\Internals\Integration\Ui\EntitySelector;

use Bitrix\Booking\Access\ResourceAction;
use Bitrix\Booking\Entity\WaitListItem\WaitListItem;
use Bitrix\Booking\Entity\WaitListItem\WaitListItemCollection;
use Bitrix\Booking\Internals\Container;
use Bitrix\Booking\Internals\Integration\Crm\ClientSearcher;
use Bitrix\Booking\Internals\Integration\Intranet\IntranetUser;
use Bitrix\Booking\Internals\Repository\ClientTypeRepositoryInterface;
use Bitrix\Booking\Provider;
use Bitrix\Main\Access\BaseAccessController;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Type\DateTime;
use Bitrix\UI\EntitySelector\BaseProvider;
use Bitrix\UI\EntitySelector\Dialog;
use Bitrix\UI\EntitySelector\Item;
use Bitrix\UI\EntitySelector\SearchQuery;

class WaitListItemProvider extends BaseProvider
{
	private const CLIENT_MODULE_ID = 'crm';

	private int $userId;
	private Provider\WaitListItemProvider $waitListItemProvider;
	private BaseAccessController $resourceAccessController;
	private ClientTypeRepositoryInterface $clientTypeRepository;
	private ClientSearcher $clientSearcher;

	private int $maxCount = 50;

	public function __construct(array $options = [])
	{
		parent::__construct();

		$this->userId = (int)CurrentUser::get()->getId();
		$this->waitListItemProvider = new Provider\WaitListItemProvider();
		$this->resourceAccessController = Container::getResourceAccessController();
		$this->clientTypeRepository = Container::getClientTypeRepository();
		$this->clientSearcher = new ClientSearcher($this->userId);
	}

	public function isAvailable(): bool
	{
		return $this->canRead();
	}

	public function getItems(array $ids): array
	{
		$ids = array_filter(array_map('intval', $ids));

		return $ids === []
			? []
			: $this->prepareDialogItems($this->getWaitListItems(['ID' => $ids], count($ids)))
		;
	}

	public function fillDialog(Dialog $dialog): void
	{
		$dialog->addRecentItems($this->prepareDialogItems($this->getWaitListItems([], $this->maxCount)));
	}

	public function doSearch(SearchQuery $searchQuery, Dialog $dialog): void
	{
		$query = trim($searchQuery->getQuery());
		if ($query === '')
		{
			return;
		}

		$dialog->addItems(
			$this->prepareDialogItems(
				$this->getWaitListItems(
					[
						'SEARCH_QUERY' => $query,
						'SEARCH_CLIENTS' => $this->getClientIdsByTypeId($query),
					],
					$this->maxCount,
				)
			)
		);
	}

	/**
	 * @return array<int, int[]>
	 */
	private function getClientIdsByTypeId(string $query): array
	{
		$result = [];

		foreach ($this->clientSearcher->searchIds($query, $this->maxCount) as $code => $clientIds)
		{
			$clientTypeId = $this->clientTypeRepository->get($code, self::CLIENT_MODULE_ID)?->getId();
			if ($clientTypeId !== null)
			{
				$result[$clientTypeId] = $clientIds;
			}
		}

		return $result;
	}

	private function getWaitListItems(array $filter, int $limit): WaitListItemCollection
	{
		if (!$this->canRead())
		{
			return new WaitListItemCollection();
		}

		$items = $this->waitListItemProvider->getList(
			gridParams: new Provider\Params\GridParams(
				limit: $limit,
				filter: new Provider\Params\WaitListItem\WaitListItemFilter($filter),
				sort: new Provider\Params\WaitListItem\WaitListItemSort(['ID' => 'DESC']),
				select: new Provider\Params\WaitListItem\WaitListItemSelect(['CLIENTS', 'NOTE']),
			),
			userId: $this->userId,
		);

		$this->waitListItemProvider->withClientsData($items, $this->userId, checkPermissions: false);

		return $items;
	}

	private function prepareDialogItems(WaitListItemCollection $waitListItems): array
	{
		return array_map(
			static function (WaitListItem $waitListItem): Item
			{
				return new Item([
					'id' => $waitListItem->getId(),
					'entityId' => EntityId::WaitListItem->value,
					'title' => self::getWaitListItemTitle($waitListItem),
					'subtitle' => $waitListItem->getNote(),
				]);
			},
			$waitListItems->getCollectionItems(),
		);
	}

	private static function getWaitListItemTitle(WaitListItem $waitListItem): string
	{
		$names = [];
		foreach ($waitListItem->getClientCollection() as $client)
		{
			$name = trim($client->getFullName());
			if ($name !== '')
			{
				$names[] = $name;
			}
		}

		if ($names !== [])
		{
			return implode(', ', $names);
		}

		$createdAt = $waitListItem->getCreatedAt();

		return Loc::getMessage(
			'BOOKING_ENTITY_SELECTOR_WAIT_LIST_ITEM_TITLE',
			[
				'#DATE#' => $createdAt === null
					? ''
					: DateTime::createFromTimestamp($createdAt)->format(DateTime::getFormat()),
			],
		) ?? '';
	}

	/** A wait list item carries personal data of its clients, so a user from outside the intranet sees none. */
	private function canRead(): bool
	{
		return IntranetUser::isFromIntranet($this->userId)
			&& $this->resourceAccessController::can(
				userId: $this->userId,
				action: ResourceAction::Read,
			)
		;
	}
}
