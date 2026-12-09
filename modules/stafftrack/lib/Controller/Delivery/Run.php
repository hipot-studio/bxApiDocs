<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Controller\Delivery;

use Bitrix\Main\Engine\ActionFilter;
use Bitrix\Main\Engine\ActionFilter\Attribute\Rule\CloseSession;
use Bitrix\Main\Engine\ActionFilter\Attribute\Rule\HttpMethod;
use Bitrix\Main\Engine\Controller;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Main\Type\Date;
use Bitrix\StaffTrack\Infrastructure\ActionFilters\DeliveriesUnavailableFilter;
use Bitrix\StaffTrack\Internal\Service\Delivery\DeliveryErrorCode;
use Bitrix\StaffTrack\Public\Command\Delivery\AddStops;
use Bitrix\StaffTrack\Public\Command\Delivery\OpenRun;
use Bitrix\StaffTrack\Public\Command\Delivery\RemoveStop;
use Bitrix\StaffTrack\Public\Provider\Delivery\RunProvider;

/**
 * Runs of the deliveries section: stafftrack.Delivery.Run.*. The defaults of the base controller (Authentication,
 * Csrf) stay, the section filter is appended to them, and the actions that change state are bound to POST.
 *
 * Dates come as `YYYY-MM-DD`; a date in any other form is refused as a missing parameter.
 */
class Run extends Controller
{
	private const DATE_PATTERN = '/^(\d{4})-(\d{2})-(\d{2})$/';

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
	 * @param string $from `YYYY-MM-DD`; today in the time zone of the user when empty
	 * @return array{runs: array}|null
	 */
	#[CloseSession]
	public function listAction(string $from = ''): ?array
	{
		$fromDate = null;
		if ($from !== '')
		{
			$fromDate = $this->readDate($from);
			if ($fromDate === null)
			{
				return null;
			}
		}

		return ['runs' => $this->provider()->list($fromDate)];
	}

	/**
	 * @return array{run: array}|null
	 */
	#[CloseSession]
	public function getAction(int $runId): ?array
	{
		return $this->answerWithRun($runId);
	}

	/**
	 * @param string $date `YYYY-MM-DD`
	 * @return array{run: array}|null
	 */
	#[HttpMethod([ActionFilter\HttpMethod::METHOD_POST])]
	public function openAction(string $date): ?array
	{
		$runDate = $this->readDate($date);
		if ($runDate === null)
		{
			return null;
		}

		return $this->answerWithRunOf((new OpenRun($this->userId))->execute($runDate));
	}

	/**
	 * @return array{run: array}|null
	 */
	#[HttpMethod([ActionFilter\HttpMethod::METHOD_POST])]
	public function removeStopAction(int $stopId): ?array
	{
		return $this->answerWithRunOf((new RemoveStop($this->userId))->execute($stopId));
	}

	/**
	 * @return array|null {summary, stages, deals} as {@see RunProvider::candidates()} gives them
	 */
	#[CloseSession]
	public function getCandidatesAction(int $runId): ?array
	{
		$result = $this->provider()->candidates($runId);
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		return $result->getData();
	}

	/**
	 * @param array $dealIds an empty list does not come in a form at all
	 * @return array{run: array, added: int, skipped: array}|null
	 */
	#[HttpMethod([ActionFilter\HttpMethod::METHOD_POST])]
	public function addStopsAction(int $runId, array $dealIds = []): ?array
	{
		$result = (new AddStops($this->userId))->execute($runId, $dealIds);
		$answer = $this->answerWithRunOf($result);
		if ($answer === null)
		{
			return null;
		}

		return $answer + [
			'added' => $result->getData()['added'],
			'skipped' => $result->getData()['skipped'],
		];
	}

	protected function provider(): RunProvider
	{
		return new RunProvider($this->userId);
	}

	/**
	 * @param Result $result data `runId` when successful
	 * @return array{run: array}|null
	 */
	private function answerWithRunOf(Result $result): ?array
	{
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		return $this->answerWithRun((int)$result->getData()['runId'], isChanged: true);
	}

	/**
	 * @param bool $isChanged the runs were changed just now and are read on the master
	 *     ({@see RunProvider::getFromMaster()})
	 * @return array{run: array}|null
	 */
	private function answerWithRun(int $runId, bool $isChanged = false): ?array
	{
		$run = $isChanged ? $this->provider()->getFromMaster($runId) : $this->provider()->get($runId);
		if ($run === null)
		{
			$this->addError(new Error('The runs are not found', DeliveryErrorCode::RUN_NOT_FOUND));

			return null;
		}

		return ['run' => $run];
	}

	/**
	 * @return Date|null null, with the error added, when the value is not a date
	 */
	private function readDate(string $value): ?Date
	{
		if (
			!preg_match(self::DATE_PATTERN, $value, $matches)
			|| !checkdate((int)$matches[2], (int)$matches[3], (int)$matches[1])
		)
		{
			$this->addError(new Error('The date is not in the YYYY-MM-DD form', self::ERROR_REQUIRED_PARAMETER));

			return null;
		}

		return new Date($value, 'Y-m-d');
	}
}
