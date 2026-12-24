<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Controller\Delivery;

use Bitrix\Main\Engine\ActionFilter;
use Bitrix\Main\Engine\ActionFilter\Attribute\Rule\CloseSession;
use Bitrix\Main\Engine\ActionFilter\Attribute\Rule\ContentType;
use Bitrix\Main\Engine\ActionFilter\Attribute\Rule\HttpMethod;
use Bitrix\Main\Engine\Controller;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Error;
use Bitrix\StaffTrack\Infrastructure\ActionFilters\DeliveriesUnavailableFilter;
use Bitrix\StaffTrack\Internal\Service\Delivery\DeliveryErrorCode;
use Bitrix\StaffTrack\Public\Command\Delivery\IssueRun;
use Bitrix\StaffTrack\Public\Provider\Delivery\RunProvider;

/**
 * Issue of the runs of the deliveries section: stafftrack.Delivery.Issue.*. The defaults of the base controller
 * (Authentication, Csrf) stay, the section filter is appended to them, and the issue is bound to POST.
 */
class Issue extends Controller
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
	 * Issues the runs to one, selected or all drivers or, issued once, creates the failed activities and those of
	 * the stops added since.
	 *
	 * @param int $driverId the driver whose stops are issued; 0 — no single driver, below 0 — refused as not valid
	 * @param array{stops?: mixed, reorderedDriverIds?: mixed}|null $expected the preview confirmed by the user
	 * @param array<mixed> $driverIds the selected drivers; empty with no single driver issues the whole date
	 * @param array<mixed> $bases with the routes on, the start base of a driver without a snapshot by driver id,
	 *     0 — «Без базы» ({@see IssueRun::execute()})
	 * @return array{
	 *     run: array,
	 *     activitiesCreated: int,
	 *     activitiesFailed: int,
	 *     skippedDeleted: int,
	 *     skippedSheets: list<array{driverId: int, code: string}>
	 * }|null
	 */
	#[CloseSession]
	#[HttpMethod([ActionFilter\HttpMethod::METHOD_POST])]
	#[ContentType([null, ActionFilter\ContentType::JSON, 'application/x-www-form-urlencoded', 'multipart/form-data'])]
	public function issueAction(
		int $runId,
		int $driverId = 0,
		?array $expected = null,
		array $driverIds = [],
		array $bases = [],
	): ?array
	{
		$result = (new IssueRun($this->userId))->execute(
			$runId,
			$driverId === 0 ? null : $driverId,
			$expected,
			$driverIds,
			$bases,
		);
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		$run = $this->provider()->getFromMaster($runId);
		if ($run === null)
		{
			$this->addError(new Error('The runs are not found', DeliveryErrorCode::RUN_NOT_FOUND));

			return null;
		}

		return [
			'run' => $run,
			'activitiesCreated' => $result->getData()['activitiesCreated'],
			'activitiesFailed' => $result->getData()['activitiesFailed'],
			'skippedDeleted' => $result->getData()['skippedDeleted'],
			'skippedSheets' => $result->getData()['skippedSheets'] ?? [],
		];
	}

	protected function provider(): RunProvider
	{
		return new RunProvider($this->userId);
	}
}
