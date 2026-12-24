<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Controller\Delivery;

use Bitrix\Main\Application;
use Bitrix\Main\Engine\ActionFilter;
use Bitrix\Main\Engine\ActionFilter\Attribute\Rule\CloseSession;
use Bitrix\Main\Engine\ActionFilter\Attribute\Rule\HttpMethod;
use Bitrix\Main\Engine\Controller;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Error;
use Bitrix\StaffTrack\Infrastructure\ActionFilters\DeliveriesUnavailableFilter;
use Bitrix\StaffTrack\Internal\Service\Delivery\DeliveryErrorCode;
use Bitrix\StaffTrack\Public\Command\Delivery\Distribute;
use Bitrix\StaffTrack\Public\Command\Delivery\ExpireRouteOptimization;
use Bitrix\StaffTrack\Public\Command\Delivery\RunRouteOptimization;
use Bitrix\StaffTrack\Public\Command\Delivery\StartRouteOptimization;
use Bitrix\StaffTrack\Public\Command\Delivery\UndoRouteOptimization;
use Bitrix\StaffTrack\Public\Provider\Delivery\RouteOptimizationProvider;
use Bitrix\StaffTrack\Public\Provider\Delivery\RunProvider;

/**
 * «Оптимизировать порядок» of a driver: stafftrack.Delivery.Optimization.*. The press and the undo are bound to POST,
 * the outcome is read by the id of the calculation. Starting a calculation requires road routing.
 */
class Optimization extends Controller
{
	private int $userId;

	protected function getDefaultPreFilters(): array
	{
		return [
			...parent::getDefaultPreFilters(),
			new DeliveriesUnavailableFilter(),
		];
	}

	protected function init(): void
	{
		parent::init();
		$this->userId = (int)CurrentUser::get()->getId();
	}

	/**
	 * @param string $date `YYYY-MM-DD`
	 * @return array{id: int}|null
	 */
	#[HttpMethod([ActionFilter\HttpMethod::METHOD_POST])]
	public function startAction(string $date, int $driverId): ?array
	{
		$day = RequestDate::read($date);
		if ($day === null)
		{
			$this->addError(new Error(RequestDate::INVALID_MESSAGE, self::ERROR_REQUIRED_PARAMETER));

			return null;
		}

		$result = (new StartRouteOptimization($this->userId))->execute($day, $driverId);
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		$id = $result->getData()['id'];
		$userId = $this->userId;
		Application::getInstance()->addBackgroundJob(static fn () => (new RunRouteOptimization($userId))->execute($id));

		return ['id' => $id];
	}

	/**
	 * A calculation still running after its deadline is read as failed ({@see ExpireRouteOptimization}).
	 *
	 * @return array{status: string, order?: list<int>, summary?: array|null}|null
	 *     {@see RouteOptimizationProvider::get()}
	 */
	#[CloseSession]
	public function getAction(int $id): ?array
	{
		(new ExpireRouteOptimization())->execute($id);
		$optimization = (new RouteOptimizationProvider($this->userId))->get($id);
		if ($optimization === null)
		{
			$this->addError(new Error('The calculation is not found', DeliveryErrorCode::OPTIMIZATION_NOT_FOUND));
		}

		return $optimization;
	}

	/** @return array{jobs: list<array{id: int, status: string}>}|null */
	#[CloseSession]
	#[HttpMethod([ActionFilter\HttpMethod::METHOD_POST])]
	public function getStatusesAction(array $ids): ?array
	{
		$readIds = array_map(
			static fn (mixed $id): int|false => is_int($id) || is_string($id)
				? filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
				: false,
			array_slice($ids, 0, Distribute::MAX_STOPS),
		);
		if (count($ids) !== count($readIds) || in_array(false, $readIds, true))
		{
			$this->addError(new Error('Invalid calculation ids', self::ERROR_REQUIRED_PARAMETER));

			return null;
		}

		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			return ['jobs' => (new RouteOptimizationProvider($this->userId))->statuses(array_values($readIds))];
		}
		finally
		{
			$pool->useMasterOnly(false);
		}
	}

	/**
	 * @return array{run: array}|null the runs of the date with the order undone
	 */
	#[HttpMethod([ActionFilter\HttpMethod::METHOD_POST])]
	public function undoAction(int $id): ?array
	{
		$result = (new UndoRouteOptimization($this->userId))->execute($id);
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		$run = (new RunProvider($this->userId))->getFromMaster($result->getData()['runId']);
		if ($run === null)
		{
			$this->addError(new Error('The runs are not found', DeliveryErrorCode::RUN_NOT_FOUND));

			return null;
		}

		return ['run' => $run];
	}
}
