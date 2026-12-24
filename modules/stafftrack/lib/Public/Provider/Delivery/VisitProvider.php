<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Provider\Delivery;

use Bitrix\Main\Config\Feature;
use Bitrix\Main\Type\Date;
use Bitrix\StaffTrack\Internal\Integration\Crm\ClientAddressReader;
use Bitrix\StaffTrack\Internal\Integration\Crm\DealProductReader;
use Bitrix\StaffTrack\Internal\Integration\Crm\DealReader;
use Bitrix\StaffTrack\Internal\Repository\Delivery\StopRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\VisitProductRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\VisitRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\ZoneRepository;
use Bitrix\StaffTrack\Internal\Service\Delivery\TariffRule;
use Bitrix\StaffTrack\Internal\Service\Delivery\UserCards;
use Bitrix\StaffTrack\Internal\Service\Office\GeoProviderAddressGeocoder;
use Bitrix\StaffTrack\Internal\Service\Office\OfficeAddressGeocoder;
use Bitrix\StaffTrack\Public\Feature\DeliveriesFlag;
use Bitrix\StaffTrack\Public\Provider\GeoProvider;

/**
 * The visit for the form of a deal, the card of its activity in CRM and the item «Visit» of the timeline menu
 * (contract VISIT-PROVIDER). The rows of the deal are read with the CRM permissions of the user: a user who may not
 * read them sees no product as deleted from the deal and gets no products to choose from.
 *
 * The reads check no rights: the controller of the form asks {@see self::canUpdateDeal()}, CRM checks its own.
 *
 * @phpstan-import-type StoredVisit from VisitRepository
 * @phpstan-import-type VisitProduct from VisitProductRepository
 * @phpstan-type VisitViewProduct array{
 *     productRowId: int,
 *     name: string,
 *     measure: ?string,
 *     quantity: float,
 *     isDeletedFromDeal: bool,
 *     inVisits: list<string>,
 * }
 * @phpstan-type VisitView array{
 *     id: int,
 *     dealId: int,
 *     activityId: ?int,
 *     state: string,
 *     isIssued: bool,
 *     isActivityDeleted: bool,
 *     date: string,
 *     window: array{from: ?int, to: ?int},
 *     address: array{text: string, latitude: ?float, longitude: ?float},
 *     comment: string,
 *     deliveryStatus: ?string,
 *     driver: ?array{id: int, name: string},
 *     products: list<VisitViewProduct>,
 * }
 * @phpstan-type FormProduct array{
 *     productRowId: int,
 *     name: string,
 *     measure: ?string,
 *     quantity: float,
 *     inVisits: list<string>,
 *     isChecked: bool,
 * }
 * @phpstan-type FormDefaults array{
 *     address: ?array{text: string, latitude: ?float, longitude: ?float},
 *     products: list<FormProduct>,
 * }
 */
class VisitProvider
{
	private const DATE_FORMAT = 'Y-m-d';

	private readonly VisitRepository $visits;
	private readonly VisitProductRepository $products;
	private readonly StopRepository $stops;

	public function __construct(protected readonly int $userId)
	{
		$this->visits = new VisitRepository();
		$this->products = new VisitProductRepository();
		$this->stops = new StopRepository();
	}

	/**
	 * @return VisitView|null null when there is no such visit
	 */
	public function get(int $visitId): ?array
	{
		$visit = $this->visits->get($visitId);
		if ($visit === null)
		{
			return null;
		}

		$stop = $this->stops->listByActivityIds([$visitId])[$visitId] ?? null;
		$driverId = (int)($stop['driverId'] ?? 0);
		$driverCard = $driverId > 0 ? ($this->userCards()->get([$driverId])[$driverId] ?? null) : null;

		return [
			'id' => $visit['id'],
			'dealId' => $visit['dealId'],
			'activityId' => $visit['activityId'],
			'state' => $visit['state'],
			'isIssued' => $stop !== null && $stop['issueId'] !== null,
			'isActivityDeleted' => $visit['isActivityDeleted'],
			'date' => $visit['date']->format(self::DATE_FORMAT),
			'window' => ['from' => $visit['windowFrom'], 'to' => $visit['windowTo']],
			'address' => [
				'text' => $visit['address'],
				'latitude' => $visit['latitude'],
				'longitude' => $visit['longitude'],
			],
			'comment' => $visit['comment'],
			'deliveryStatus' => $visit['deliveryStatus'],
			'driver' => $driverCard === null ? null : ['id' => $driverCard['id'], 'name' => $driverCard['name']],
			'products' => $this->productsOf($visit),
		];
	}

	/**
	 * What the form of a visit of the deal starts with (Р50): the address of the client of the deal and every
	 * product row of the deal, checked when no other active visit of the deal has it.
	 *
	 * @param int|null $exceptVisitId the visit being edited: its own rows are not «in a visit»
	 * @return FormDefaults
	 */
	public function formDefaults(int $dealId, ?int $exceptVisitId = null): array
	{
		$address = $this->clientAddressReader()->forDeal($this->userId, $dealId);
		return [
			'address' => $address === null
				? null
				: [
					'text' => $address['text'],
					'latitude' => $address['latitude'],
					'longitude' => $address['longitude'],
				],
			'products' => $this->dealProductOptions($dealId, $exceptVisitId),
		];
	}

	/**
	 * @return list<FormProduct>
	 */
	public function dealProductOptions(int $dealId, ?int $exceptVisitId = null): array
	{
		$rows = $this->dealProductReader()->rows($this->userId, $dealId);
		if ($rows === [])
		{
			return [];
		}

		$inVisits = $this->datesByRows($dealId, $exceptVisitId);
		$products = [];
		foreach ($rows as $row)
		{
			$dates = $inVisits[$row['productRowId']] ?? [];
			$products[] = [
				'productRowId' => $row['productRowId'],
				'name' => $row['name'],
				'measure' => $row['measure'],
				'quantity' => $row['quantity'],
				'inVisits' => $dates,
				'isChecked' => $dates === [],
			];
		}

		return $products;
	}

	/**
	 * Whether the user may change the deal in CRM: only then he creates and edits its visits (ERR-006).
	 */
	public function canUpdateDeal(int $dealId): bool
	{
		return $this->dealReader()->canUpdate($this->userId, $dealId);
	}

	/**
	 * The address of a place on the map of the form, named as the places of offices and check-ins are
	 * ({@see GeoProvider}): only the OSM source is asked, whatever map source the portal has chosen for CRM.
	 *
	 * @return string|null null when the place is not found or the source does not answer
	 */
	public function addressAt(float $latitude, float $longitude): ?string
	{
		return $this->pointGeocoder()->shortAddress($latitude, $longitude);
	}

	/**
	 * Whether the stop of the visit is issued to a driver: the visit and its activity are read only then.
	 */
	public function isIssued(int $visitId): bool
	{
		$stop = $this->stops->listByActivityIds([$visitId])[$visitId] ?? null;

		return $stop !== null && $stop['issueId'] !== null;
	}

	/**
	 * Whether an activity of CRM may be tied to the visit: a draft not yet tied to its activity or a cancelled visit
	 * whose activity comes back from the recycle bin.
	 */
	public function isAwaitingActivity(int $visitId): bool
	{
		$visit = $this->visits->get($visitId);
		if ($visit === null)
		{
			return false;
		}

		return ($visit['state'] === VisitRepository::STATE_DRAFT && $visit['activityId'] === null)
			|| $visit['state'] === VisitRepository::STATE_CANCELLED
		;
	}

	/**
	 * The item «Visit» of the timeline menu of the deal: shown when the section is on and has zones (Р64, AC-044),
	 * restricted by the tariff below Professional (AC-043).
	 *
	 * @return array{isAvailable: bool, isTariffRestricted: bool}
	 */
	public function menuState(int $dealId): array
	{
		return [
			'isAvailable' => $dealId > 0 && $this->isFlagEnabled() && $this->hasZones(),
			'isTariffRestricted' => !$this->isTariffAllowed(),
		];
	}

	protected function isFlagEnabled(): bool
	{
		return Feature::isEnabled(DeliveriesFlag::class);
	}

	protected function hasZones(): bool
	{
		return (new ZoneRepository())->hasAny();
	}

	protected function isTariffAllowed(): bool
	{
		return (new TariffRule())->isAllowed();
	}

	protected function dealReader(): DealReader
	{
		return new DealReader();
	}

	protected function dealProductReader(): DealProductReader
	{
		return new DealProductReader();
	}

	protected function clientAddressReader(): ClientAddressReader
	{
		return new ClientAddressReader();
	}

	protected function userCards(): UserCards
	{
		return new UserCards();
	}

	protected function pointGeocoder(): OfficeAddressGeocoder
	{
		return new GeoProviderAddressGeocoder();
	}

	/**
	 * @param StoredVisit $visit
	 * @return list<VisitViewProduct>
	 */
	private function productsOf(array $visit): array
	{
		$products = $this->products->listByVisits([$visit['id']])[$visit['id']] ?? [];
		if ($products === [])
		{
			return [];
		}

		// A deal the user may not read or that is gone does not come back: its rows are unknown, and a product must
		// not be shown as deleted from it. A readable deal without rows has every product deleted.
		$dealId = $visit['dealId'];
		$dealRows = $this->dealProductReader()->rowsByDeals($this->userId, [$dealId])[$dealId] ?? null;
		$dealRowIds = $dealRows === null ? null : array_column($dealRows, 'productRowId');
		$inVisits = $this->datesByRows($visit['dealId'], $visit['id']);

		return array_map(
			static fn (array $product): array => [
				'productRowId' => $product['productRowId'],
				'name' => $product['name'],
				'measure' => $product['measure'],
				'quantity' => $product['quantity'],
				'isDeletedFromDeal' => $dealRowIds !== null
					&& !in_array($product['productRowId'], $dealRowIds, true),
				'inVisits' => $inVisits[$product['productRowId']] ?? [],
			],
			$products,
		);
	}

	/**
	 * @return array<int, list<string>> product row identifier => dates 'Y-m-d' of the other active visits, ascending
	 */
	private function datesByRows(int $dealId, ?int $exceptVisitId): array
	{
		$datesByRows = [];
		foreach ($this->products->listByDeal($dealId) as $rowId => $visits)
		{
			$dates = [];
			foreach ($visits as $visit)
			{
				if ($visit['visitId'] !== $exceptVisitId)
				{
					$dates[] = $this->formatDate($visit['date']);
				}
			}

			if ($dates !== [])
			{
				$dates = array_values(array_unique($dates));
				sort($dates);
				$datesByRows[$rowId] = $dates;
			}
		}

		return $datesByRows;
	}

	private function formatDate(Date $date): string
	{
		return $date->format(self::DATE_FORMAT);
	}
}
