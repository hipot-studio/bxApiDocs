<?php

declare(strict_types=1);

namespace Bitrix\Booking\Internals\Integration\Ui\EntitySelector;

use Bitrix\Booking\Access\ResourceAction;
use Bitrix\Booking\Entity\Booking\Booking;
use Bitrix\Booking\Entity\Booking\BookingCollection;
use Bitrix\Booking\Internals\Container;
use Bitrix\Booking\Internals\Integration\Intranet\IntranetUser;
use Bitrix\Booking\Provider;
use Bitrix\Main\Access\BaseAccessController;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Type\DateTime;
use Bitrix\UI\EntitySelector\BaseProvider;
use Bitrix\UI\EntitySelector\Dialog;
use Bitrix\UI\EntitySelector\Item;
use Bitrix\UI\EntitySelector\SearchQuery;

class BookingProvider extends BaseProvider
{
	private int $userId;
	private Provider\BookingProvider $bookingProvider;
	private BaseAccessController $resourceAccessController;

	private int $maxCount = 20;

	public function __construct(array $options = [])
	{
		parent::__construct();

		$this->userId = (int)CurrentUser::get()->getId();
		$this->bookingProvider = new Provider\BookingProvider();
		$this->resourceAccessController = Container::getResourceAccessController();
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
			: $this->prepareDialogItems($this->getBookings(['ID' => $ids], count($ids)))
		;
	}

	public function doSearch(SearchQuery $searchQuery, Dialog $dialog): void
	{
		$dialog->addItems(
			$this->prepareDialogItems(
				$this->getBookings(['SEARCH_QUERY' => $searchQuery->getQuery()], $this->maxCount),
			),
		);
	}

	public function fillDialog(Dialog $dialog): void
	{
		$dialog->addRecentItems($this->prepareDialogItems($this->getBookings([], $this->maxCount)));
	}

	private function getBookings(array $filter, int $limit): BookingCollection
	{
		if (!$this->canRead())
		{
			return new BookingCollection();
		}

		return $this->bookingProvider->getList(
			gridParams: new Provider\Params\GridParams(
				limit: $limit,
				filter: new Provider\Params\Booking\BookingFilter($filter),
				sort: new Provider\Params\Booking\BookingSort(['ID' => 'DESC']),
				select: new Provider\Params\Booking\BookingSelect(['RESOURCES']),
			),
			userId: $this->userId,
		);
	}

	private function prepareDialogItems(BookingCollection $bookings): array
	{
		return array_map(
			static function (Booking $booking): Item
			{
				return new Item([
					'id' => $booking->getId(),
					'entityId' => EntityId::Booking->value,
					'title' => self::getBookingTitle($booking),
					'subtitle' => $booking->getPrimaryResource()?->getName(),
				]);
			},
			$bookings->getCollectionItems(),
		);
	}

	private static function getBookingTitle(Booking $booking): string
	{
		$name = trim((string)$booking->getName());
		if ($name !== '')
		{
			return $name;
		}

		$dateFrom = $booking->getDatePeriod()?->getDateFrom();

		return Loc::getMessage(
			'BOOKING_ENTITY_SELECTOR_BOOKING_TITLE',
			[
				'#DATE#' => $dateFrom === null
					? ''
					: DateTime::createFromTimestamp($dateFrom->getTimestamp())->format(DateTime::getFormat()),
			],
		) ?? '';
	}

	/** A booking carries personal data of its clients, so a user from outside the intranet sees none. */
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
