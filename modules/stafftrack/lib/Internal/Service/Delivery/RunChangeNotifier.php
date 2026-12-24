<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Delivery;

use Bitrix\Main\Application;
use Bitrix\Main\Config\Feature;
use Bitrix\Main\Type\Date;
use Bitrix\Main\Type\DateTime;
use Bitrix\StaffTrack\Internal\Integration\Pull\PushCommand;
use Bitrix\StaffTrack\Internal\Integration\Pull\PushSender;
use Bitrix\StaffTrack\Internal\Integration\Pull\Tag;
use Bitrix\StaffTrack\Internal\Repository\Delivery\StopRepository;
use Bitrix\StaffTrack\Public\Feature\DeliveriesFlag;
use Bitrix\StaffTrack\Public\Provider\Delivery\DeliveriesAvailabilityProvider;
use Bitrix\StaffTrack\Public\Services\Delivery\DeliveriesMenuCounter;

/**
 * Gathers the dates of the deliveries changed by the hit and tells them to the pages of the section after the response.
 * A change that may move the counts of the steps ({@see DeliveryCounts}) also counts the number of the menu of the
 * portal anew; a change of the view only — the color of a driver, a pin, a print — keeps the counts as they are.
 *
 * @phpstan-import-type StoredStop from StopRepository
 */
class RunChangeNotifier
{
	private const DATE_FORMAT = 'Y-m-d';
	private const MODULE_ID = 'stafftrack';
	private const IMMEDIATE_PLAN_BATCH_SIZE = 10;

	private static ?self $instance = null;

	/** @var array<string, true> */
	private array $dates = [];
	private bool $isAllDates = false;
	private bool $isCountChanged = false;

	/** @var array<int, true> */
	private array $planEffects = [];

	private bool $reconcilesExecutorPlans = false;

	public function __construct(bool $reconcilesExecutorPlans = false)
	{
		$this->reconcilesExecutorPlans = $reconcilesExecutorPlans;
	}

	public static function getInstance(): self
	{
		self::$instance ??= new self(reconcilesExecutorPlans: true);

		return self::$instance;
	}

	/**
	 * The dates of a change that may move the counts of the steps.
	 */
	public function addDates(Date ...$dates): void
	{
		if (empty($dates))
		{
			return;
		}

		$this->isCountChanged = true;
		$this->collectDates($dates);
	}

	/** @param StoredStop $stop */
	public function addStopChange(array $stop): void
	{
		$date = $stop['deliveryDate'];
		if ($stop['driverId'] !== null && $stop['issueId'] !== null && $stop['visitId'] !== null)
		{
			$this->addExecutorPlanChange($stop['driverId'], $date);
		}
		else
		{
			$this->addDates($date);
		}
	}

	public function addExecutorPlanChange(int $actorId, Date $date): void
	{
		if ($this->reconcilesExecutorPlans && $this->isFlagEnabled())
		{
			try
			{
				$effectId = $this->executorPlanReconciler()->onTrackedPlan($actorId, $date);
				if ($effectId !== null)
				{
					$this->planEffects[$effectId] = true;
				}
			}
			catch (\Throwable $exception)
			{
				ExecutorEffectLog::failure('plan change', $exception::class);
			}
		}

		$this->addDates($date);
	}

	public function addIssuedPlanEffects(Date $date, int ...$effectIds): void
	{
		if ($this->reconcilesExecutorPlans)
		{
			$this->planEffects += array_fill_keys($effectIds, true);
		}

		$this->addDates($date);
	}

	/**
	 * The dates of a change of the view only: the counts of the steps stay.
	 */
	public function addViewDates(Date ...$dates): void
	{
		if (empty($dates))
		{
			return;
		}

		$this->collectDates($dates);
	}

	/**
	 * A change of every date that may move the counts of the steps.
	 */
	public function addAllDates(): void
	{
		$this->isCountChanged = true;
		$this->collectAllDates();
	}

	/**
	 * A change of the view of every date only: the counts of the steps stay.
	 */
	public function addViewAllDates(): void
	{
		$this->collectAllDates();
	}

	/**
	 * Whether a change gathered for the flush may move the counts of the steps.
	 */
	public function isCountChanged(): bool
	{
		return $this->isCountChanged;
	}

	/**
	 * @return array{dates: list<string>, isAllDates: bool}
	 */
	public function pending(): array
	{
		$dates = array_keys($this->dates);
		sort($dates, SORT_STRING);

		return [
			'dates' => $dates,
			'isAllDates' => $this->isAllDates,
		];
	}

	public function flush(): void
	{
		if ($this->isEmpty())
		{
			return;
		}

		$params = $this->pending();
		$isCountChanged = $this->isCountChanged;
		$effectIds = array_keys(array_slice($this->planEffects, 0, self::IMMEDIATE_PLAN_BATCH_SIZE, true));
		$this->dates = [];
		$this->isAllDates = false;
		$this->isCountChanged = false;
		$this->planEffects = [];

		try
		{
			if (!$this->isFlagEnabled())
			{
				return;
			}

			if ($isCountChanged)
			{
				$this->refreshMenuCounterSafely();
			}

			$userIds = $this->availableUserIds($this->subscriberIds());
			if ($userIds !== [])
			{
				$this->send($userIds, $params);
			}
		}
		finally
		{
			if ($effectIds !== [])
			{
				$this->scheduleExecutorPlans($effectIds);
			}
		}
	}

	protected function executorPlanReconciler(): ExecutorPlanReconciler
	{
		return new ExecutorPlanReconciler();
	}

	/** @param list<int> $effectIds */
	protected function scheduleExecutorPlans(array $effectIds): void
	{
		// Pull sends its queued events at JOB_PRIORITY_LOW.
		Application::getInstance()->addBackgroundJob(
			$this->dispatchExecutorPlans(...),
			[$effectIds],
			Application::JOB_PRIORITY_LOW - 1,
		);
	}

	/** @param list<int> $effectIds */
	private function dispatchExecutorPlans(array $effectIds): void
	{
		$worker = new ExecutorPlanNotificationWorker();
		foreach ($effectIds as $id)
		{
			try
			{
				$worker->runOne($id, new DateTime());
			}
			catch (\Throwable $exception)
			{
				ExecutorEffectLog::failure('plan effect:' . $id, $exception::class);
			}
		}
	}

	protected function scheduleFlush(): void
	{
		Application::getInstance()->addBackgroundJob([$this, 'flush']);
	}

	/**
	 * The number of the menu of the portal goes to those who opened the section, whether they watch it now or not. The
	 * number is counted by a later pass: the hit only requests it and does not wait for it.
	 */
	protected function refreshMenuCounter(): void
	{
		(new DeliveriesMenuCounter())->requestRefresh();
	}

	protected function log(string $message): void
	{
		AddMessage2Log($message, self::MODULE_ID);
	}

	protected function isFlagEnabled(): bool
	{
		return Feature::isEnabled(DeliveriesFlag::class);
	}

	/**
	 * @return list<int>
	 */
	protected function subscriberIds(): array
	{
		return PushSender::usersByTag(Tag::getDeliveriesRunsTag());
	}

	/**
	 * @param list<int> $userIds
	 * @return list<int>
	 */
	protected function availableUserIds(array $userIds): array
	{
		return (new DeliveriesAvailabilityProvider())->filterAvailable($userIds);
	}

	/**
	 * @param list<int> $userIds
	 * @param array{dates: list<string>, isAllDates: bool} $params
	 */
	protected function send(array $userIds, array $params): void
	{
		PushSender::sendToUsers($userIds, PushCommand::DELIVERY_RUNS_CHANGED, $params);
	}

	/**
	 * A failure of the number of the menu keeps the change from no one who watches the section.
	 */
	private function refreshMenuCounterSafely(): void
	{
		try
		{
			$this->refreshMenuCounter();
		}
		catch (\Throwable $exception)
		{
			$this->log(
				'RunChangeNotifier: the number of the menu is not counted anew: ' . $exception::class
				. ' at ' . $exception->getFile() . ':' . $exception->getLine(),
			);
		}
	}

	/**
	 * @param array<Date> $dates
	 */
	private function collectDates(array $dates): void
	{
		$wasEmpty = $this->isEmpty();
		foreach ($dates as $date)
		{
			$this->dates[$date->format(self::DATE_FORMAT)] = true;
		}

		$this->scheduleIfFirst($wasEmpty);
	}

	private function collectAllDates(): void
	{
		$wasEmpty = $this->isEmpty();
		$this->isAllDates = true;

		$this->scheduleIfFirst($wasEmpty);
	}

	private function isEmpty(): bool
	{
		return empty($this->dates) && !$this->isAllDates;
	}

	private function scheduleIfFirst(bool $wasEmpty): void
	{
		if ($wasEmpty)
		{
			$this->scheduleFlush();
		}
	}
}
