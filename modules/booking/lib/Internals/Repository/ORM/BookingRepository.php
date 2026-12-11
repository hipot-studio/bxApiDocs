<?php

declare(strict_types=1);

namespace Bitrix\Booking\Internals\Repository\ORM;

use Bitrix\Booking\Entity\Booking\Booking;
use Bitrix\Booking\Entity\Booking\BookingDeletionScenario;
use Bitrix\Booking\Entity\Booking\BookingCollection;
use Bitrix\Booking\Internals\Container;
use Bitrix\Booking\Internals\Exception\Booking\CreateBookingException;
use Bitrix\Booking\Internals\Exception\Booking\RemoveBookingException;
use Bitrix\Booking\Internals\Model\BookingTable;
use Bitrix\Booking\Internals\Model\Enum\EntityType;
use Bitrix\Booking\Internals\Model\Enum\NoteType;
use Bitrix\Booking\Entity;
use Bitrix\Booking\Internals\Repository\BookingRepositoryInterface;
use Bitrix\Booking\Internals\Repository\ORM\Mapper\BookingMapper;
use Bitrix\Booking\Internals\Repository\ORM\Trait\NoteTrait;
use Bitrix\Booking\Internals\Service\BookingSkuService;
use Bitrix\Booking\Internals\Service\Rrule;
use Bitrix\Booking\Provider\BookingProvider;
use Bitrix\Booking\Provider\Params\Booking\BookingFilter;
use Bitrix\Booking\Provider\Params\Booking\BookingSelect;
use Bitrix\Booking\Provider\Params\Booking\BookingSort;
use Bitrix\Booking\Provider\Params\FilterInterface;
use Bitrix\Booking\Provider\Params\GridParams;
use Bitrix\Main\ORM\Fields\ExpressionField;
use Bitrix\Main\ORM\Query\Query;
use Bitrix\Main\ORM\Query\QueryHelper;
use Bitrix\Main\Type\DateTime;
use DateTimeImmutable;
use DateTimeZone;

class BookingRepository implements BookingRepositoryInterface
{
	use NoteTrait;

	private const PERIOD_ROW_SELECT = [
		'ID',
		'IS_RECURRING',
		'RRULE',
		'DATE_FROM',
		'TIMEZONE_FROM',
		'DATE_TO',
		'TIMEZONE_TO',
	];

	public function __construct(
		private readonly BookingMapper $mapper,
		private readonly BookingSkuService $bookingSkuService,
	)
	{
	}

	public function getQuery(FilterInterface|null $filter = null): Query
	{
		$query = BookingTable::query();

		if ($filter !== null)
		{
			$filter->prepareQuery($query);
			$query->where($filter->prepareFilter());
		}

		return $query;
	}

	public function getList(
		int|null $limit = null,
		int|null $offset = null,
		FilterInterface|null $filter = null,
		array|null $sort = null,
		array|null $select = null,
		int|null $userId = null,
	): Entity\Booking\BookingCollection
	{
		$query = BookingTable::query()
			->setSelect(array_merge(['*'], $select ?: []))
		;

		if ($limit !== null)
		{
			$query->setLimit($limit);
		}

		if ($offset !== null)
		{
			$query->setOffset($offset);
		}

		if ($filter !== null)
		{
			$filter->prepareQuery($query);
			$query->where($filter->prepareFilter());
		}

		if ($sort !== null)
		{
			$query->setOrder($sort);
		}

		$ormBookings = QueryHelper::decompose($query);

		$bookings = [];
		foreach ($ormBookings as $ormBooking)
		{
			$bookings[] = $this->mapper->convertFromOrm($ormBooking);
		}

		return new Entity\Booking\BookingCollection(...$bookings);
	}

	/**
	 * @return array<int, array{skuId: int, productRowId: int|null, count: int}>
	 */
	public function getSkuUsage(FilterInterface|null $filter = null): array
	{
		$rows = $this->getQuery($filter)
			->setSelect([
				'SKU_ID' => 'SKUS.SKU_ID',
				'PRODUCT_ROW_ID' => 'SKUS.PRODUCT_ROW_ID',
				'CNT',
			])
			// DISTINCT keeps the count on link rows even if the filter joins another one-to-many relation
			->registerRuntimeField(new ExpressionField('CNT', 'COUNT(DISTINCT %s)', 'SKUS.ID'))
			->whereNotNull('SKUS.SKU_ID')
			->setGroup([
				'SKUS.SKU_ID',
				'SKUS.PRODUCT_ROW_ID',
			])
			->setOrder([
				'SKUS.SKU_ID' => 'ASC',
				'SKUS.PRODUCT_ROW_ID' => 'ASC',
			])
			->fetchAll()
		;

		return array_map(
			static fn (array $row): array => [
				'skuId' => (int)$row['SKU_ID'],
				'productRowId' => isset($row['PRODUCT_ROW_ID']) ? (int)$row['PRODUCT_ROW_ID'] : null,
				'count' => (int)$row['CNT'],
			],
			$rows,
		);
	}

	/**
	 * The general period filter has no cursor and takes a series in by its stretch, not by its occurrences.
	 *
	 * @return int[]
	 */
	public function getIdsOfResourceInPeriod(
		int $resourceId,
		int $from,
		int $to,
		int|null $limit = null,
		int|null $afterId = null,
	): array
	{
		$ids = [];
		$cursor = $afterId;

		do
		{
			$query = $this->getResourceInPeriodQuery($resourceId, $from, $to)
				->setSelect(self::PERIOD_ROW_SELECT)
				// the cursor goes on by this order, written over the relation column so the storage stops at the limit
				->setOrder(['RESOURCES.BOOKING_ID' => 'ASC'])
			;

			if ($cursor !== null)
			{
				$query->where('ID', '>', $cursor);
			}

			if ($limit !== null)
			{
				$query->setLimit($limit);
			}

			$rows = $query->fetchAll();
			foreach ($rows as $row)
			{
				$cursor = (int)$row['ID'];
				if (!$this->occupiesPeriod($row, $from, $to))
				{
					continue;
				}

				$ids[] = $cursor;
				if (count($ids) === $limit)
				{
					return $ids;
				}
			}
		}
		// a series passed over leaves the limit unfilled, and the rows after it may still fill it
		while ($limit !== null && count($rows) === $limit);

		return $ids;
	}

	public function getCountOfResourceInPeriod(int $resourceId, int $from, int $to): int
	{
		$count = (int)$this->getResourceInPeriodQuery($resourceId, $from, $to)
			->where('IS_RECURRING', '=', 'N')
			->setSelect(['COUNT'])
			->registerRuntimeField('COUNT', new ExpressionField('COUNT', 'COUNT(*)'))
			->fetch()['COUNT']
		;

		$seriesRows = $this->getResourceInPeriodQuery($resourceId, $from, $to)
			->where('IS_RECURRING', '=', 'Y')
			->setSelect(self::PERIOD_ROW_SELECT)
			->fetchAll()
		;
		foreach ($seriesRows as $row)
		{
			if ($this->occupiesPeriod($row, $from, $to))
			{
				$count++;
			}
		}

		return $count;
	}

	/**
	 * The count and the cursor must answer by the same condition, or progress stops meeting the bookings.
	 * For a series the condition holds for the whole stretch up to DATE_MAX, so occupiesPeriod() finishes it.
	 */
	private function getResourceInPeriodQuery(int $resourceId, int $from, int $to): Query
	{
		return BookingTable::query()
			->where('IS_DELETED', '=', 'N')
			->where('RESOURCES.RESOURCE_ID', $resourceId)
			->where('DATE_FROM', '<', $to)
			->where('DATE_MAX', '>', $from)
		;
	}

	/**
	 * A series between two of its occurrences does not occupy the period, however far its stretch reaches.
	 */
	private function occupiesPeriod(array $row, int $from, int $to): bool
	{
		if ($row['IS_RECURRING'] !== 'Y')
		{
			return true;
		}

		try
		{
			$rrule = new Rrule(
				(string)$row['RRULE'],
				new Entity\DatePeriod(
					$this->createMoment((int)$row['DATE_FROM'], (string)$row['TIMEZONE_FROM']),
					$this->createMoment((int)$row['DATE_TO'], (string)$row['TIMEZONE_TO']),
				),
			);
		}
		catch (\Throwable)
		{
			// a rule that cannot be read keeps the series in the period rather than lets it slip out
			return true;
		}

		foreach ($rrule->getDatePeriodsSequence() as $occurrence)
		{
			if ($occurrence->getDateFrom()->getTimestamp() >= $to)
			{
				return false;
			}

			if ($occurrence->getDateTo()->getTimestamp() > $from)
			{
				return true;
			}
		}

		return false;
	}

	private function createMoment(int $timestamp, string $timezone): DateTimeImmutable
	{
		return (new DateTimeImmutable('@' . $timestamp))->setTimezone(new DateTimeZone($timezone));
	}

	public function getIntersectionsList(
		Entity\Booking\Booking $booking,
		int|null $userId = null,
		int|null $limit = null
	): Entity\Booking\BookingCollection
	{
		$filter = [
			'WITHIN' => [
				'DATE_FROM' => $booking->getDatePeriod()?->getDateFrom()?->getTimestamp(),
				'DATE_TO' => $booking->getMaxDate()?->getTimestamp(),
			],
			'RESOURCE_ID' => $booking->getResourceCollection()->getEntityIds(),
		];
		if ($booking->getId())
		{
			$filter['!ID'] = $booking->getId();
		}

		$result = new Entity\Booking\BookingCollection();

		$intersectingBookingCollection = $this->getList(
			limit: $limit,
			filter: new BookingFilter($filter),
			sort: (new BookingSort([
				'DATE_FROM' => 'ASC',
				'IS_RECURRING' => 'ASC',
			]))->prepareSort(),
			select: (new BookingSelect(['RESOURCES']))->prepareSelect(),
			userId: $userId,
		);
		foreach ($intersectingBookingCollection as $intersectingBooking)
		{
			$intersect = $intersectingBooking->doEventsIntersect($booking);
			if (!$intersect)
			{
				continue;
			}

			$result->add($intersectingBooking);
			if ($limit !== null && $result->count() >= $limit)
			{
				break;
			}
		}

		return $result;
	}

	public function getById(
		int $id,
		int $userId = 0,
		bool $withCounters = true,
		bool $withClientsData = true,
		bool $withExternalData = true,
		bool $withSkus = true,
	): Entity\Booking\Booking|null
	{
		return $this
			->getByIds([$id], $userId, $withCounters, $withClientsData, $withExternalData, $withSkus)
			->getFirstCollectionItem()
		;
	}

	/**
	 * The enrichments below batch over a collection: read one by one, the client data goes to CRM per booking.
	 *
	 * @param int[] $ids
	 */
	public function getByIds(
		array $ids,
		int $userId = 0,
		bool $withCounters = true,
		bool $withClientsData = true,
		bool $withExternalData = true,
		bool $withSkus = true,
	): Entity\Booking\BookingCollection
	{
		$ids = array_values(array_filter(array_map('intval', $ids)));
		if (empty($ids))
		{
			return new Entity\Booking\BookingCollection();
		}

		// todo: needs refactoring, repository should not know about providers
		$provider = new BookingProvider();

		$collection = $provider->getList(
			gridParams: new GridParams(
				limit: count($ids),
				filter: new BookingFilter(['ID' => $ids]),
				select: new BookingSelect([
					'CLIENTS',
					'RESOURCES',
					'EXTERNAL_DATA',
					'SKUS',
					'NOTE',
					'CLIENT_NOTE',
				])
			),
			userId: $userId
		);

		if ($withCounters)
		{
			$provider->withCounters($collection, $userId);
		}

		if ($withClientsData)
		{
			$provider->withClientsData($collection, $userId, checkPermissions: false);
		}

		if ($withExternalData)
		{
			$provider->withExternalData($collection, $userId, checkPermissions: false);
		}

		if ($withSkus)
		{
			$this->withSkus($collection);
		}

		return $collection;
	}

	public function getByIdForManager(int $id): Entity\Booking\Booking|null
	{
		$select = new BookingSelect([
			'RESOURCES',
			'NOTE',
			'CLIENT_NOTE',
			'SKUS',
		]);

		$ormBooking = BookingTable::query()
			->setSelect(array_merge(['*'], $select->prepareSelect()))
			->where('ID', '=', $id)
			->exec()
			->fetchObject()
		;

		if (!$ormBooking)
		{
			return null;
		}

		$booking = $this->mapper->convertFromOrm($ormBooking);
		$this->withSkus(new BookingCollection($booking));

		return $booking;
	}

	public function save(Entity\Booking\Booking $booking): int
	{
		$ormBooking = $this->mapper->convertToOrm($booking);
		$result = $ormBooking->save();
		if (!$result->isSuccess())
		{
			throw new CreateBookingException($result->getErrors()[0]->getMessage());
		}

		$this->handleNote(
			$ormBooking,
			$booking->getNote(),
			$result->getId(),
			EntityType::Booking,
			NoteType::Manager,
		);

		$this->handleNote(
			$ormBooking,
			$booking->getClientNote(),
			$result->getId(),
			EntityType::Booking,
			NoteType::Client,
		);

		return $result->getId();
	}

	public function remove(
		int $id,
		BookingDeletionScenario|null $deletionScenario = null,
	): void
	{
		$fields = [
			'IS_DELETED' => 'Y',
			'DELETED_AT' => new DateTime(),
		];
		if ($deletionScenario !== null)
		{
			$fields['DELETION_SCENARIO'] = $deletionScenario->value;
		}

		$result = BookingTable::update($id, $fields);
		if (!$result->isSuccess())
		{
			throw new RemoveBookingException($result->getErrors()[0]->getMessage());
		}
	}

	public function withSkus(BookingCollection $collection): self
	{
		$skuCollections = array_map(
			static fn(Booking $booking) => $booking->getSkuCollection(),
			$collection->getCollectionItems(),
		);

		$this->bookingSkuService->loadForCollection(...$skuCollections);

		return $this;
	}

	public function withClientData(BookingCollection $collection): self
	{
		$clientCollections = array_map(
			static fn(Booking $booking) => $booking->getClientCollection(),
			$collection->getCollectionItems(),
		);

		Container::getCrmClientDataLoader()->loadDataForCollection(
			0,
			false,
			...$clientCollections,
		);

		return $this;
	}
}
