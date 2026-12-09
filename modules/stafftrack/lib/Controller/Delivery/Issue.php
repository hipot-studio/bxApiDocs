<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Controller\Delivery;

use Bitrix\Main\Engine\ActionFilter;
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
	 * Issues the runs or, issued once, creates the failed activities and those of the stops added since.
	 *
	 * @return array{run: array, activitiesCreated: int, activitiesFailed: int}|null
	 */
	#[HttpMethod([ActionFilter\HttpMethod::METHOD_POST])]
	public function issueAction(int $runId): ?array
	{
		$result = (new IssueRun($this->userId))->execute($runId);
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
		];
	}

	protected function provider(): RunProvider
	{
		return new RunProvider($this->userId);
	}
}
