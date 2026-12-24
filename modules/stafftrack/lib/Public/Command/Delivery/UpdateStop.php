<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Command\Delivery;

use Bitrix\Main\Application;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Main\Type\Date;
use Bitrix\StaffTrack\Internal\Integration\Crm\DealReader;
use Bitrix\StaffTrack\Internal\Repository\Delivery\DistributionSettingsRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\RunRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\StopRepository;
use Bitrix\StaffTrack\Internal\Service\Delivery\DeliveryErrorCode;
use Bitrix\StaffTrack\Internal\Service\Delivery\PastDateRule;
use Bitrix\StaffTrack\Internal\Service\Delivery\RunChangeNotifier;
use Bitrix\StaffTrack\Internal\Service\Delivery\Source\DeliveryActivitySource;
use Bitrix\StaffTrack\Internal\Service\Delivery\Source\DeliveryActivitySourceFactory;
use Bitrix\StaffTrack\Internal\Service\Delivery\Visit\VisitEditor;
use Bitrix\StaffTrack\Public\Provider\Delivery\RunProvider;
use Bitrix\StaffTrack\Public\Provider\Delivery\VisitProvider;

/**
 * The logist edits the visit of an unissued stop: the date (Р45), the window, the address, the comment and the
 * products (Р49), each changed group with the value he saw (Р62). The rights to the deal are not needed (Р49, Р58).
 * A new date moves the stop to the runs of that date. A stop of a past date is refused whatever the groups, the date
 * included.
 *
 * With the routing on the logist sets the time at an unissued stop as well (PRD Д-1): 1…240 minutes or none, the
 * time of the portal, with the value he saw. It is a field of the stop, not of the visit: a stop without a visit takes
 * it too. With the groups of the visit it is checked and written by the editor under the same lock, so a stale value
 * of any of them writes nothing.
 *
 * The visit in the answer names its deal and its activity in CRM only when the user can read the deal, as the stops
 * of {@see RunProvider} do; otherwise `dealId` and `activityId` are null.
 */
class UpdateStop
{
	private const FIELD_SERVICE_MINUTES = 'serviceMinutes';

	private readonly StopRepository $stopRepository;

	public function __construct(protected readonly int $userId)
	{
		$this->stopRepository = new StopRepository();
	}

	/**
	 * @param array $changes groups `date: 'Y-m-d'`, `window: {from, to}`, `address: {text, latitude, longitude}`,
	 *     `comment`, `products: list<{productRowId, quantity}>`; with the routing on `serviceMinutes`
	 * @param array $expected the values the logist saw: `date`, `window`, `address` (text and coordinates), `comment`, `products`,
	 *     `serviceMinutes`
	 * @return Result data `runId` — the runs the stop was in, `visit` — the view of {@see VisitProvider::get()}
	 *     without the deal and the activity for a user who cannot read the deal, null for a stop without a visit;
	 *     the refusal {@see DeliveryErrorCode::STOP_CHANGED} carries the current visit in `customData.visit`;
	 *     {@see DeliveryErrorCode::DATE_PAST} when the stop is on a past date;
	 *     {@see DeliveryErrorCode::VISIT_CANCELLED} when the changes have a date and the manager cancelled the visit
	 */
	public function execute(int $stopId, array $changes, array $expected): Result
	{
		$result = new Result();

		$stop = $this->stopRepository->get($stopId);
		$refusal = $stop === null ? null : (new PastDateRule())->refusal($stop['deliveryDate'], $this->today());
		if ($refusal !== null)
		{
			return $result->addError($refusal);
		}

		$service = null;
		if (array_key_exists(self::FIELD_SERVICE_MINUTES, $changes))
		{
			$service = $this->readServiceMinutes($changes[self::FIELD_SERVICE_MINUTES], $expected);
			if ($service === null)
			{
				return $result->addError(new Error(
					'The field of the stop is invalid',
					DeliveryErrorCode::FIELD_INVALID,
					['field' => self::FIELD_SERVICE_MINUTES],
				));
			}

			unset($changes[self::FIELD_SERVICE_MINUTES]);
		}

		if ($service !== null && $changes === [])
		{
			$serviceError = $this->setServiceMinutes($stopId, $service['minutes'], $service['seen']);
			if ($serviceError !== null)
			{
				return $result->addError($this->withVisit($serviceError));
			}

			$visitId = $stop['visitId'] ?? null;

			return $result->setData([
				'runId' => $stop['runId'] ?? null,
				'visit' => $visitId === null ? null : $this->readFromMaster($visitId),
			]);
		}

		$edited = $this->editor()->editStop($stopId, $changes, $expected, $service);
		if (!$edited->isSuccess())
		{
			foreach ($edited->getErrors() as $error)
			{
				$result->addError($this->withVisit($error));
			}

			return $result;
		}

		return $result->setData([
			'runId' => $edited->getData()['runId'],
			'visit' => $this->readFromMaster((int)$edited->getData()['visitId']),
		]);
	}

	protected function activitySource(): DeliveryActivitySource
	{
		return DeliveryActivitySourceFactory::create();
	}

	protected function today(): Date
	{
		return Date::createFromTimestamp(time() + \CTimeZone::GetOffset($this->userId));
	}

	protected function editor(): VisitEditor
	{
		return new VisitEditor($this->userId, $this->activitySource());
	}

	protected function visitProvider(): VisitProvider
	{
		return new VisitProvider($this->userId);
	}

	protected function dealReader(): DealReader
	{
		return new DealReader();
	}

	protected function lockRuns(int $runId): bool
	{
		return (new RunRepository())->lock($runId);
	}

	/**
	 * @param array $expected
	 * @return array{minutes: ?int, seen: ?int}|null the minutes and the minutes the logist saw, null — the time of
	 *     the portal; null when either is not valid
	 */
	private function readServiceMinutes(mixed $value, array $expected): ?array
	{
		if (!array_key_exists(self::FIELD_SERVICE_MINUTES, $expected))
		{
			return null;
		}

		$minutes = $this->readMinutes($value);
		$seen = $this->readMinutes($expected[self::FIELD_SERVICE_MINUTES]);
		if (
			$minutes === false
			|| $seen === false
			|| (
				$minutes !== null
				&& (
					$minutes < DistributionSettingsRepository::MIN_SERVICE_MINUTES
					|| $minutes > DistributionSettingsRepository::MAX_SERVICE_MINUTES
				)
			)
		)
		{
			return null;
		}

		return ['minutes' => $minutes, 'seen' => $seen];
	}

	/**
	 * @return int|null|false null for none, false for a value that is not a whole number
	 */
	private function readMinutes(mixed $value): int|null|false
	{
		if ($value === null || $value === '')
		{
			return null;
		}

		if (is_int($value))
		{
			return $value;
		}

		return is_string($value) && preg_match('/^\d{1,4}$/', $value) ? (int)$value : false;
	}

	/**
	 * Writes the time at the stop under the lock of its runs, while the stop is not issued and has the time the
	 * logist saw.
	 */
	private function setServiceMinutes(int $stopId, ?int $minutes, ?int $seen): ?Error
	{
		$stop = $this->stopRepository->get($stopId);
		if ($stop === null)
		{
			return new Error('The stop is not found', DeliveryErrorCode::RUN_NOT_FOUND);
		}

		if (!$this->lockRuns($stop['runId']))
		{
			return new Error('The runs are held by another operation', DeliveryErrorCode::BUSY);
		}

		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			$isSet = $this->stopRepository->setServiceMinutesIf($stopId, $stop['runId'], $seen, $minutes);
			$held = $isSet ? $stop : $this->stopRepository->get($stopId);
		}
		finally
		{
			$pool->useMasterOnly(false);
			(new RunRepository())->unlock($stop['runId']);
		}

		if ($isSet)
		{
			RunChangeNotifier::getInstance()->addDates($stop['deliveryDate']);

			return null;
		}

		if ($held !== null && $held['runId'] === $stop['runId'] && $held['issueId'] !== null)
		{
			return new Error('The stop is issued', DeliveryErrorCode::STOP_ISSUED);
		}

		return new Error(
			'The stop is changed by another operation',
			DeliveryErrorCode::STOP_CHANGED,
			$stop['visitId'] === null ? null : ['visitId' => $stop['visitId']],
		);
	}

	private function withVisit(Error $error): Error
	{
		$visitId = (int)($error->getCustomData()['visitId'] ?? 0);
		if ($error->getCode() !== DeliveryErrorCode::STOP_CHANGED || $visitId <= 0)
		{
			return $error;
		}

		return new Error($error->getMessage(), $error->getCode(), ['visit' => $this->readFromMaster($visitId)]);
	}

	private function readFromMaster(int $visitId): ?array
	{
		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			$visit = $this->visitProvider()->get($visitId);
		}
		finally
		{
			$pool->useMasterOnly(false);
		}

		return $visit === null ? null : $this->withoutHiddenDeal($visit);
	}

	/**
	 * The deal is readable as for the stops of {@see RunProvider}: CRM gives it back and it is not restricted.
	 */
	private function withoutHiddenDeal(array $visit): array
	{
		$deal = $this->dealReader()->byIds($this->userId, [$visit['dealId']])[$visit['dealId']] ?? null;
		if ($deal !== null && !$deal['restricted'])
		{
			return $visit;
		}

		return array_merge($visit, ['dealId' => null, 'activityId' => null]);
	}
}
