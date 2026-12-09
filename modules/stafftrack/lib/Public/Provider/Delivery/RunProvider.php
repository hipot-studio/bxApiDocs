<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Provider\Delivery;

use Bitrix\Main\Application;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Main\Type\Date;
use Bitrix\Main\Web\Json;
use Bitrix\StaffTrack\Internal\Integration\Crm\ClientReader;
use Bitrix\StaffTrack\Internal\Integration\Crm\DealReader;
use Bitrix\StaffTrack\Internal\Repository\Delivery\RunRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\StopRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\ZoneRepository;
use Bitrix\StaffTrack\Internal\Service\Delivery\CandidateRule;
use Bitrix\StaffTrack\Internal\Service\Delivery\DeliveryErrorCode;
use Bitrix\StaffTrack\Internal\Service\Delivery\ListOrder;
use Bitrix\StaffTrack\Internal\Service\Delivery\UserCards;

/**
 * Runs of the deliveries section as the client shows them: the list of the runs of every author from a date on,
 * one set of runs with its stops grouped by driver and the deals of CRM offered for a set of runs. The group without
 * a driver goes first, then the drivers by name; the stops of a group go in the order of the list ({@see ListOrder})
 * and are numbered within it.
 *
 * Dates go out as `YYYY-MM-DD`, the time of an issue — as ISO 8601. A user that is gone has an empty name.
 * The title of the deal of a stop goes out only when the user can read the deal in CRM (A7), otherwise the stop is
 * `restricted`; its client and its place — the address, the coordinates and the window — only when the user can
 * read the client as well.
 *
 * @phpstan-import-type Client from RegistryProvider
 * @phpstan-import-type StoredStop from StopRepository
 * @phpstan-import-type StoredZone from ZoneRepository
 * @phpstan-type ListedRun array{
 *     id: int,
 *     date: string,
 *     authorId: int,
 *     authorName: string,
 *     status: string,
 *     stopCount: int,
 *     driverCount: int,
 * }
 * @phpstan-type RunStop array{
 *     id: int,
 *     number: int,
 *     dealId: int,
 *     dealTitle: string|null,
 *     clientName: string|null,
 *     address: string|null,
 *     latitude: float|null,
 *     longitude: float|null,
 *     windowFrom: int|null,
 *     windowTo: int|null,
 *     driverId: int|null,
 *     reason: array{code: string, zoneTitle: string|null}|null,
 *     issued: bool,
 *     crmMark: string,
 *     restricted: bool,
 * }
 * @phpstan-type RunGroup array{
 *     driverId: int|null,
 *     driverName: string|null,
 *     driverAvatar: string|null,
 *     zoneTitles: list<string>,
 *     stopCount: int,
 *     windowFrom: int|null,
 *     windowTo: int|null,
 *     stops: list<RunStop>,
 * }
 * @phpstan-type Run array{
 *     id: int,
 *     date: string,
 *     authorId: int,
 *     authorName: string,
 *     status: string,
 *     issuedAt: string|null,
 *     canIssue: bool,
 *     groups: list<RunGroup>,
 * }
 * @phpstan-type Candidates array{
 *     summary: array{total: int, eligible: int, alreadyInRuns: int, withoutAddress: int, otherDays: int},
 *     stages: list<array{id: string, name: string}>,
 *     deals: list<array{
 *         dealId: int,
 *         title: string,
 *         clientName: string,
 *         address: string,
 *         windowFrom: int|null,
 *         windowTo: int|null,
 *     }>,
 * }
 * @phpstan-type DealFields array{dealTitle: string, clientName: string|null}
 */
class RunProvider
{
	private const DATE_FORMAT = 'Y-m-d';
	private const STAGES_MODULE_ID = 'stafftrack';
	private const STAGES_OPTION_NAME = 'deliveries_stages';
	private const SUMMARY_KEYS = [
		CandidateRule::REASON_ALREADY_IN_RUNS => 'alreadyInRuns',
		CandidateRule::REASON_WITHOUT_ADDRESS => 'withoutAddress',
		CandidateRule::REASON_OTHER_DAYS => 'otherDays',
	];

	public function __construct(protected readonly int $userId)
	{
	}

	/**
	 * @param Date|null $from today in the time zone of the user when not given
	 * @return list<ListedRun> by date, then by identifier
	 */
	public function list(?Date $from = null): array
	{
		$runs = $this->runRepository()->listFrom($from ?? $this->today());
		$cards = $this->userCards()->get(array_column($runs, 'authorId'));

		$listed = [];
		foreach ($runs as $run)
		{
			$listed[] = [
				'id' => $run['id'],
				'date' => $run['date']->format(self::DATE_FORMAT),
				'authorId' => $run['authorId'],
				'authorName' => $cards[$run['authorId']]['name'] ?? '',
				'status' => $run['status'],
				'stopCount' => $run['stopCount'],
				'driverCount' => $run['driverCount'],
			];
		}

		return $listed;
	}

	/**
	 * The client of a stop and its place go out only when the user can read the client in CRM as well.
	 *
	 * @return Run|null
	 */
	public function get(int $runId): ?array
	{
		$run = $this->runRepository()->get($runId);
		if ($run === null)
		{
			return null;
		}

		$stops = $this->stopRepository()->listByRun($runId);
		$zones = $stops === [] ? [] : $this->zoneRepository()->listAll();
		$driverIds = array_values(array_filter(array_column($stops, 'driverId'), 'is_int'));
		$cards = $this->userCards()->get([$run['authorId'], ...$driverIds]);
		$dealFields = $this->readDealFields($stops);

		return [
			'id' => $run['id'],
			'date' => $run['date']->format(self::DATE_FORMAT),
			'authorId' => $run['authorId'],
			'authorName' => $cards[$run['authorId']]['name'] ?? '',
			'status' => $run['status'],
			'issuedAt' => $run['issuedAt']?->format(\DateTimeInterface::ATOM),
			'canIssue' => $this->canIssue($run['date'], $stops),
			'groups' => $this->group($stops, $zones, $cards, $dealFields),
		];
	}

	/**
	 * The runs right after the caller changed them. The commands write in the master-only mode of the pool, and such
	 * a write does not bind the later reading of the tables to the master
	 * ({@see \Bitrix\Main\Data\ConnectionPool::getSlaveConnection()}), so the runs are read on the master here.
	 *
	 * @return Run|null
	 */
	public function getFromMaster(int $runId): ?array
	{
		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);

		try
		{
			return $this->get($runId);
		}
		finally
		{
			$pool->useMasterOnly(false);
		}
	}

	/**
	 * The deals of CRM on the delivery stages that the user can read, one page of them (ADR §5), checked by
	 * {@see CandidateRule} for the date of the runs: the reasons the deals are refused are counted, the eligible deals
	 * are offered with their client from the registry.
	 *
	 * @return Result data — {@see Candidates}; errors {@see DeliveryErrorCode::RUN_NOT_FOUND},
	 *     {@see DeliveryErrorCode::CRM_ACCESS_DENIED}
	 */
	public function candidates(int $runId): Result
	{
		$result = new Result();

		$run = $this->runRepository()->get($runId);
		if ($run === null)
		{
			return $result->addError(new Error('The runs are not found', DeliveryErrorCode::RUN_NOT_FOUND));
		}

		$dealReader = $this->dealReader();
		if (!$dealReader->canReadDeals($this->userId))
		{
			return $result->addError(new Error('The deals are not available', DeliveryErrorCode::CRM_ACCESS_DENIED));
		}

		['categoryId' => $categoryId, 'stageIds' => $stageIds] = $this->deliveryStages();
		$deals = $dealReader->onStages($this->userId, $stageIds);
		$registryByKey = $deals === [] ? [] : array_column($this->registryProvider()->list(), null, 'key');
		$dealIdsInRuns = $this->stopRepository()->dealIdsInRunsFrom($this->today(), array_column($deals, 'id'));
		$rule = new CandidateRule();

		$summary = [
			'total' => count($deals),
			'eligible' => 0,
			'alreadyInRuns' => 0,
			'withoutAddress' => 0,
			'otherDays' => 0,
		];
		$offered = [];
		foreach ($deals as $deal)
		{
			$inRuns = in_array($deal['id'], $dealIdsInRuns, true);
			$verdict = $rule->evaluate($deal, $registryByKey, $run['date'], $inRuns);
			if ($verdict['reason'] !== null)
			{
				$summary[self::SUMMARY_KEYS[$verdict['reason']]]++;

				continue;
			}

			/** @var Client $client the rule gives a client to every deal it takes */
			$client = $verdict['client'];
			$summary['eligible']++;
			$offered[] = [
				'dealId' => $deal['id'],
				'title' => $deal['title'],
				'clientName' => $client['name'],
				'address' => $client['address'],
				'windowFrom' => $client['windowFrom'],
				'windowTo' => $client['windowTo'],
			];
		}

		return $result->setData([
			'summary' => $summary,
			'stages' => $this->presentStages($categoryId, $stageIds),
			'deals' => $offered,
		]);
	}

	protected function runRepository(): RunRepository
	{
		return new RunRepository();
	}

	protected function stopRepository(): StopRepository
	{
		return new StopRepository();
	}

	protected function zoneRepository(): ZoneRepository
	{
		return new ZoneRepository();
	}

	protected function userCards(): UserCards
	{
		return new UserCards();
	}

	protected function dealReader(): DealReader
	{
		return new DealReader();
	}

	protected function clientReader(): ClientReader
	{
		return new ClientReader();
	}

	protected function registryProvider(): RegistryProvider
	{
		return new RegistryProvider($this->userId);
	}

	/**
	 * The delivery stages of deals as the seed of the stand writes them: `{categoryId, stageIds}`.
	 */
	protected function readStagesOption(): string
	{
		return Option::get(self::STAGES_MODULE_ID, self::STAGES_OPTION_NAME, '');
	}

	/**
	 * Today in the time zone of the user.
	 */
	protected function today(): Date
	{
		return Date::createFromTimestamp(time() + \CTimeZone::GetOffset($this->userId));
	}

	/**
	 * @return array{categoryId: int, stageIds: list<string>} no stages when the option is not set or is broken
	 */
	private function deliveryStages(): array
	{
		try
		{
			$stages = Json::decode($this->readStagesOption());
		}
		catch (ArgumentException)
		{
			$stages = null;
		}

		if (!is_array($stages))
		{
			return ['categoryId' => 0, 'stageIds' => []];
		}

		$stageIds = is_array($stages['stageIds'] ?? null) ? $stages['stageIds'] : [];

		return [
			'categoryId' => (int)($stages['categoryId'] ?? 0),
			'stageIds' => array_values(array_filter($stageIds, 'is_string')),
		];
	}

	/**
	 * @param list<string> $stageIds
	 * @return list<array{id: string, name: string}> in the given order; a stage the user cannot read or that is gone
	 *     is left out
	 */
	private function presentStages(int $categoryId, array $stageIds): array
	{
		$names = $stageIds === [] ? [] : $this->dealReader()->stageNames($this->userId, $categoryId);

		$stages = [];
		foreach ($stageIds as $stageId)
		{
			if (isset($names[$stageId]))
			{
				$stages[] = ['id' => $stageId, 'name' => $names[$stageId]];
			}
		}

		return $stages;
	}

	/**
	 * Reads the deals of the stops with the Restricted mode of CRM and the names of their clients.
	 *
	 * @param list<StoredStop> $stops
	 * @return array<int, DealFields> stop id => fields of a stop whose deal the user can read; the name of the client
	 *     is null when the user cannot read the client
	 */
	private function readDealFields(array $stops): array
	{
		if ($stops === [])
		{
			return [];
		}

		$deals = $this->dealReader()->byIds($this->userId, array_column($stops, 'dealId'));

		$readableStops = [];
		$clientIdsByType = [];
		foreach ($stops as $stop)
		{
			$deal = $deals[$stop['dealId']] ?? null;
			if ($deal !== null && !$deal['restricted'])
			{
				$readableStops[] = [$stop, (string)$deal['title']];
				$clientIdsByType[$stop['clientType']][] = $stop['clientId'];
			}
		}

		$clientNames = [];
		foreach ($clientIdsByType as $type => $clientIds)
		{
			$clientNames[$type] = $this->clientReader()->names($this->userId, $type, $clientIds);
		}

		$fields = [];
		foreach ($readableStops as [$stop, $dealTitle])
		{
			$fields[$stop['id']] = [
				'dealTitle' => $dealTitle,
				'clientName' => $clientNames[$stop['clientType']][$stop['clientId']] ?? null,
			];
		}

		return $fields;
	}

	/**
	 * Repeats the checks of an issue: the date is not past and every stop that is not issued yet has a driver.
	 *
	 * @param list<StoredStop> $stops
	 */
	private function canIssue(Date $date, array $stops): bool
	{
		if ($date->format(self::DATE_FORMAT) < $this->today()->format(self::DATE_FORMAT))
		{
			return false;
		}

		foreach ($stops as $stop)
		{
			if ($stop['issueId'] === null && $stop['driverId'] === null)
			{
				return false;
			}
		}

		return true;
	}

	/**
	 * @param list<StoredStop> $stops by identifier
	 * @param list<StoredZone> $zones by identifier
	 * @param array<int, array{id: int, name: string, avatar: string}> $cards
	 * @param array<int, DealFields> $dealFields stop id => fields of a stop whose deal the user can read
	 * @return list<RunGroup>
	 */
	private function group(array $stops, array $zones, array $cards, array $dealFields): array
	{
		$zoneTitles = array_column($zones, 'title', 'id');

		/** @var array<int, list<StoredStop>> $stopsByDriver */
		$stopsByDriver = [];
		$driverlessStops = [];
		foreach ($stops as $stop)
		{
			if ($stop['driverId'] === null)
			{
				$driverlessStops[] = $stop;
			}
			else
			{
				$stopsByDriver[$stop['driverId']][] = $stop;
			}
		}

		$groups = [];
		if ($driverlessStops !== [])
		{
			$groups[] = $this->presentGroup(null, null, null, [], $driverlessStops, $zoneTitles, $dealFields);
		}

		$driverGroups = [];
		foreach ($stopsByDriver as $driverId => $driverStops)
		{
			$driverGroups[] = $this->presentGroup(
				$driverId,
				$cards[$driverId]['name'] ?? '',
				$cards[$driverId]['avatar'] ?? '',
				$this->zoneTitlesOf($driverId, $zones),
				$driverStops,
				$zoneTitles,
				$dealFields,
			);
		}

		usort(
			$driverGroups,
			static fn (array $left, array $right): int => self::orderKey($left) <=> self::orderKey($right),
		);

		return [...$groups, ...$driverGroups];
	}

	/**
	 * Drivers go by name regardless of the case, namesakes by identifier.
	 *
	 * @param RunGroup $group
	 * @return array{string, int|null}
	 */
	private static function orderKey(array $group): array
	{
		return [mb_strtolower((string)$group['driverName']), $group['driverId']];
	}

	/**
	 * The window of a group runs from the start of the first window of its list to the end of the last one, of the
	 * windows the group shows.
	 *
	 * @param list<string> $driverZoneTitles
	 * @param list<StoredStop> $stops by identifier
	 * @param array<int, string> $zoneTitles zone id => title
	 * @param array<int, DealFields> $dealFields stop id => fields of a stop whose deal the user can read
	 * @return RunGroup
	 */
	private function presentGroup(
		?int $driverId,
		?string $driverName,
		?string $driverAvatar,
		array $driverZoneTitles,
		array $stops,
		array $zoneTitles,
		array $dealFields,
	): array
	{
		$presentedStops = [];
		foreach ((new ListOrder())->sort($stops) as $index => $stop)
		{
			$presentedStops[] = $this->presentStop($stop, $index + 1, $zoneTitles, $dealFields[$stop['id']] ?? null);
		}
		$windowStarts = array_values(array_filter(array_column($presentedStops, 'windowFrom'), 'is_int'));
		$windowEnds = array_values(array_filter(array_column($presentedStops, 'windowTo'), 'is_int'));

		return [
			'driverId' => $driverId,
			'driverName' => $driverName,
			'driverAvatar' => $driverAvatar,
			'zoneTitles' => $driverZoneTitles,
			'stopCount' => count($stops),
			'windowFrom' => $windowStarts[0] ?? null,
			'windowTo' => $windowEnds === [] ? null : $windowEnds[count($windowEnds) - 1],
			'stops' => $presentedStops,
		];
	}

	/**
	 * The address, the coordinates and the window of a stop tell where and when its client is delivered to: they go out
	 * only when the user can read both the deal and the client, by the names {@see ClientReader} gave.
	 *
	 * @param StoredStop $stop
	 * @param array<int, string> $zoneTitles zone id => title
	 * @param DealFields|null $dealFields null when the user cannot read the deal or the deal is gone
	 * @return RunStop
	 */
	private function presentStop(array $stop, int $number, array $zoneTitles, ?array $dealFields): array
	{
		$isReadable = $dealFields !== null;
		$isPlaceShown = $isReadable && $dealFields['clientName'] !== null;

		$reason = null;
		if ($stop['reasonCode'] !== null)
		{
			$reason = [
				'code' => $stop['reasonCode'],
				'zoneTitle' => $stop['reasonZoneId'] === null ? null : ($zoneTitles[$stop['reasonZoneId']] ?? null),
			];
		}

		return [
			'id' => $stop['id'],
			'number' => $number,
			'dealId' => $stop['dealId'],
			'dealTitle' => $dealFields['dealTitle'] ?? null,
			'clientName' => $dealFields['clientName'] ?? null,
			'address' => $isPlaceShown ? $stop['address'] : null,
			'latitude' => $isPlaceShown ? $stop['latitude'] : null,
			'longitude' => $isPlaceShown ? $stop['longitude'] : null,
			'windowFrom' => $isPlaceShown ? $stop['windowFrom'] : null,
			'windowTo' => $isPlaceShown ? $stop['windowTo'] : null,
			'driverId' => $stop['driverId'],
			'reason' => $reason,
			'issued' => $stop['issueId'] !== null,
			'crmMark' => $stop['crmMark'],
			'restricted' => !$isReadable,
		];
	}

	/**
	 * @param list<StoredZone> $zones by identifier
	 * @return list<string>
	 */
	private function zoneTitlesOf(int $driverId, array $zones): array
	{
		$titles = [];
		foreach ($zones as $zone)
		{
			if (in_array($driverId, $zone['driverIds'], true))
			{
				$titles[] = $zone['title'];
			}
		}

		return $titles;
	}
}
