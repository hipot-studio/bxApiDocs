<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Command\Delivery;

use Bitrix\Main\Application;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\Config\Option;
use Bitrix\Main\DB\Connection;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Main\Type\Date;
use Bitrix\Main\Web\Json;
use Bitrix\StaffTrack\Internal\Integration\Crm\DealReader;
use Bitrix\StaffTrack\Internal\Repository\Delivery\RunRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\StopRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\ZoneRepository;
use Bitrix\StaffTrack\Internal\Service\Delivery\CandidateRule;
use Bitrix\StaffTrack\Internal\Service\Delivery\DeliveryErrorCode;
use Bitrix\StaffTrack\Internal\Service\Delivery\DriverAssigner;
use Bitrix\StaffTrack\Public\Provider\Delivery\RegistryProvider;

/**
 * Adds the deals of CRM chosen in "Take from CRM" to a set of runs, whoever their author is (AC-025). Every deal is
 * checked again (AC-027): the user reads it, it is on a delivery stage, and {@see CandidateRule} takes it. A taken
 * deal becomes a stop with a copy of its client, address, coordinates and window from the registry and with the
 * date of the runs. Its driver is picked by {@see DriverAssigner} once, as the stop is added (AC-036): the stops given
 * to a driver earlier in the same call count along with the stored ones.
 *
 * CRM is read first; then, under the lock of adding on the portal ({@see StopRepository::lockAdding()}), the runs the
 * deals already stand in are checked, the drivers are picked and the stops are written, so two additions at once
 * do not put one deal into two runs and count the stops of the drivers one after another.
 *
 * @phpstan-import-type Client from RegistryProvider
 * @phpstan-import-type NewStop from StopRepository
 */
class AddStops
{
	/** The deal is gone or the user cannot read it. */
	public const REASON_NOT_FOUND = 'not_found';
	/** The deal is not on any of the delivery stages. */
	public const REASON_OTHER_STAGE = 'other_stage';

	private const STAGES_MODULE_ID = 'stafftrack';
	private const STAGES_OPTION_NAME = 'deliveries_stages';
	private const ADDRESS_MAX_LENGTH = 500;

	private readonly RunRepository $runRepository;
	private readonly StopRepository $stopRepository;

	public function __construct(protected readonly int $userId)
	{
		$this->runRepository = new RunRepository();
		$this->stopRepository = new StopRepository();
	}

	/**
	 * @param array $dealIds deal identifiers, as numbers or as text; repeats and values that are not identifiers
	 *     are dropped
	 * @return Result data `runId`, `added` — the number of stops added, `skipped` — `[{dealId, reason}]` in the order
	 *     of the deals, the reason being one of {@see CandidateRule} or of this class; errors
	 *     {@see DeliveryErrorCode::RUN_NOT_FOUND}, {@see DeliveryErrorCode::CRM_ACCESS_DENIED},
	 *     {@see DeliveryErrorCode::BUSY}
	 */
	public function execute(int $runId, array $dealIds): Result
	{
		$result = new Result();

		$run = $this->runRepository->get($runId);
		if ($run === null)
		{
			return $result->addError(new Error('The runs are not found', DeliveryErrorCode::RUN_NOT_FOUND));
		}

		$dealReader = $this->dealReader();
		if (!$dealReader->canReadDeals($this->userId))
		{
			return $result->addError(new Error('The deals are not available', DeliveryErrorCode::CRM_ACCESS_DENIED));
		}

		$dealIds = $this->readDealIds($dealIds);
		if ($dealIds === [])
		{
			return $result->setData(['runId' => $runId, 'added' => 0, 'skipped' => []]);
		}

		$deals = $dealReader->byIds($this->userId, $dealIds);
		$stageIds = $this->deliveryStageIds();
		$registryByKey = array_column($this->registryProvider()->list(), null, 'key');

		if (!$this->lockAdding())
		{
			return $result->addError(
				new Error('The adding of stops is held by another operation', DeliveryErrorCode::BUSY),
			);
		}

		// Taking a lock switches the pool back off the master, and a replica a moment behind would miss the stops
		// an addition that held the lock just before has written.
		$this->useMasterOnly(true);

		try
		{
			$dealIdsInRuns = $this->stopRepository->dealIdsInRunsFrom($this->today(), $dealIds);
			$rule = new CandidateRule();

			$stops = [];
			$skipped = [];
			foreach ($dealIds as $dealId)
			{
				$deal = $deals[$dealId] ?? null;
				if ($deal === null || $deal['restricted'])
				{
					$skipped[] = ['dealId' => $dealId, 'reason' => self::REASON_NOT_FOUND];

					continue;
				}

				if (!in_array($deal['stageId'], $stageIds, true))
				{
					$skipped[] = ['dealId' => $dealId, 'reason' => self::REASON_OTHER_STAGE];

					continue;
				}

				$inRuns = in_array($dealId, $dealIdsInRuns, true);
				$verdict = $rule->evaluate($deal, $registryByKey, $run['date'], $inRuns);
				if ($verdict['reason'] !== null)
				{
					$skipped[] = ['dealId' => $dealId, 'reason' => $verdict['reason']];

					continue;
				}

				/** @var Client $client the rule gives a client to every deal it takes */
				$client = $verdict['client'];
				$stops[] = $this->buildStop($runId, $run['date'], $dealId, $client);
			}

			$this->addStops($this->assignDrivers($stops, $run['date']));
		}
		finally
		{
			$this->useMasterOnly(false);
			$this->stopRepository->unlockAdding();
		}

		return $result->setData(['runId' => $runId, 'added' => count($stops), 'skipped' => $skipped]);
	}

	protected function dealReader(): DealReader
	{
		return new DealReader();
	}

	protected function registryProvider(): RegistryProvider
	{
		return new RegistryProvider($this->userId);
	}

	protected function zoneRepository(): ZoneRepository
	{
		return new ZoneRepository();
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

	protected function lockAdding(): bool
	{
		return $this->stopRepository->lockAdding();
	}

	/**
	 * @return list<int> unique positive identifiers in the given order
	 */
	private function readDealIds(array $values): array
	{
		$dealIds = [];
		foreach ($values as $value)
		{
			$dealId = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
			if (is_int($dealId))
			{
				$dealIds[$dealId] = $dealId;
			}
		}

		return array_values($dealIds);
	}

	/**
	 * @return list<string> none when the option is not set or is broken
	 */
	private function deliveryStageIds(): array
	{
		try
		{
			$stages = Json::decode($this->readStagesOption());
		}
		catch (ArgumentException)
		{
			return [];
		}

		$stageIds = is_array($stages) && is_array($stages['stageIds'] ?? null) ? $stages['stageIds'] : [];

		return array_values(array_filter($stageIds, 'is_string'));
	}

	/**
	 * @param Client $client
	 * @return NewStop
	 */
	private function buildStop(int $runId, Date $date, int $dealId, array $client): array
	{
		return [
			'runId' => $runId,
			'deliveryDate' => $date,
			'dealId' => $dealId,
			'clientType' => $client['type'],
			'clientId' => $client['id'],
			'address' => mb_substr($client['address'], 0, self::ADDRESS_MAX_LENGTH),
			'latitude' => $client['latitude'],
			'longitude' => $client['longitude'],
			'windowFrom' => $client['windowFrom'],
			'windowTo' => $client['windowTo'],
		];
	}

	/**
	 * @param list<NewStop> $stops
	 * @return list<NewStop> the stops with their drivers and the reasons of the choice
	 */
	private function assignDrivers(array $stops, Date $date): array
	{
		if ($stops === [])
		{
			return [];
		}

		$zones = $this->zoneRepository()->listAll();
		$countByDriver = $this->stopRepository->countByDriverOn($date);
		$assigner = new DriverAssigner();

		foreach ($stops as $index => $stop)
		{
			$assignment = $assigner->assign(
				$stop['latitude'] ?? null,
				$stop['longitude'] ?? null,
				$zones,
				$countByDriver,
			);
			$stops[$index]['driverId'] = $assignment['driverId'];
			$stops[$index]['reasonCode'] = $assignment['reasonCode'];
			$stops[$index]['reasonZoneId'] = $assignment['zoneId'];

			if ($assignment['driverId'] !== null)
			{
				$countByDriver[$assignment['driverId']] = ($countByDriver[$assignment['driverId']] ?? 0) + 1;
			}
		}

		return $stops;
	}

	private function useMasterOnly(bool $state): void
	{
		Application::getInstance()->getConnectionPool()->useMasterOnly($state);
	}

	/**
	 * @param list<NewStop> $stops
	 */
	private function addStops(array $stops): void
	{
		if ($stops === [])
		{
			return;
		}

		/** @var Connection $connection */
		$connection = Application::getConnection();
		$connection->startTransaction();
		try
		{
			foreach ($stops as $stop)
			{
				$this->stopRepository->add($stop);
			}
			$connection->commitTransaction();
		}
		catch (\Throwable $exception)
		{
			$connection->rollbackTransaction();

			throw $exception;
		}
	}
}
