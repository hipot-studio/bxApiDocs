<?php

namespace Bitrix\BIConnector\Internal\Operation\Builder\Dashboard;

use Bitrix\BIConnector\Integration\Superset\Model\Dashboard;
use Bitrix\BIConnector\Integration\Superset\Model\SupersetDashboardTable;
use Bitrix\BIConnector\Internal\Operation\Builder\Actor;
use Bitrix\BIConnector\Internal\Operation\Builder\FailureCode;
use Bitrix\BIConnector\Internal\Operation\Builder\Refusal;
use Bitrix\Main\Error;
use Bitrix\Main\Result;

/**
 * New title and description of a custom dashboard the actor may edit. The title is set through the domain
 * Dashboard::changeTitle() the web rename uses, so Superset and the local row change together; the description
 * is kept where the "About the report" form keeps it. A field passed as null stays as it is.
 */
final class RenameDashboardOperation
{
	private readonly DashboardGuard $guard;
	private readonly DraftOnlyRule $draftRule;

	public function __construct(?DashboardGuard $guard = null, ?DraftOnlyRule $draftRule = null)
	{
		$this->guard = $guard ?? new DashboardGuard();
		$this->draftRule = $draftRule ?? new DraftOnlyRule();
	}

	/**
	 * The rename as it would happen, without changing anything.
	 *
	 * Data: `oldTitle`, `newTitle` (the current title when it is not changed); `oldDescription`,
	 * `newDescription` when the description is changed.
	 */
	public function preview(
		int $dashboardId,
		?string $title,
		Actor $actor,
		DraftPolicy $policy,
		?string $description = null,
	): Result
	{
		$loaded = $this->load($dashboardId, $title, $actor, $policy);
		if (!$loaded->isSuccess())
		{
			return $loaded;
		}

		$oldTitle = (string)$loaded->getData()['dashboard']->getTitle();
		$data = [
			'oldTitle' => $oldTitle,
			'newTitle' => $title !== null ? trim($title) : $oldTitle,
		];
		if ($description !== null)
		{
			$data['oldDescription'] = (string)DashboardDescription::read($dashboardId);
			$data['newDescription'] = trim($description);
		}

		return (new Result())->setData($data);
	}

	/**
	 * Data: the answer of update_dashboard_metadata — `id`, `name`, `published`; `description` when it is changed.
	 */
	public function execute(
		int $dashboardId,
		?string $title,
		Actor $actor,
		DraftPolicy $policy,
		?string $description = null,
	): Result
	{
		$loaded = $this->load($dashboardId, $title, $actor, $policy);
		if (!$loaded->isSuccess())
		{
			return $loaded;
		}

		/** @var \Bitrix\BIConnector\Integration\Superset\Model\SupersetDashboard $dashboard */
		$dashboard = $loaded->getData()['dashboard'];

		$draft = $this->draftRule->recheck($dashboardId, $policy);
		if (!$draft->isSuccess())
		{
			return $draft;
		}

		$oldDescription = $description !== null ? DashboardDescription::read($dashboardId) : null;
		if ($description !== null)
		{
			$written = DashboardDescription::write($dashboardId, $description);
			if (!$written->isSuccess())
			{
				return Refusal::unavailableBi(
					$written->getErrors(),
					['stage' => 'update_dashboard_metadata.description', 'dashboard_id' => $dashboardId],
				);
			}
		}

		if ($title !== null)
		{
			$changed = (new Dashboard($dashboard))->changeTitle(trim($title));
			if (!$changed->isSuccess())
			{
				if ($description !== null)
				{
					$restored = DashboardDescription::write($dashboardId, $oldDescription ?? '');
					if (!$restored->isSuccess())
					{
						return Refusal::unavailableBi($restored->getErrors(), [
							'stage' => 'update_dashboard_metadata.rollback', 'dashboard_id' => $dashboardId,
						]);
					}
				}

				return Refusal::unavailableBi(
					$changed->getErrors(),
					[
						'stage' => 'update_dashboard_metadata',
						'user_id' => $actor->userId,
						'dashboard_id' => $dashboardId,
						'external_id' => (int)$dashboard->getExternalId(),
					],
					$changed->getData()['sourceError'] ?? null,
				);
			}
		}

		$data = [
			'id' => $dashboardId,
			'name' => (string)$dashboard->getTitle(),
			'published' => $dashboard->getStatus() === SupersetDashboardTable::DASHBOARD_STATUS_READY,
		];
		if ($description !== null)
		{
			$data['description'] = trim($description);
		}

		return (new Result())->setData($data);
	}

	private function load(int $dashboardId, ?string $title, Actor $actor, DraftPolicy $policy): Result
	{
		if ($title !== null && trim($title) === '')
		{
			return (new Result())->addError(new Error(
				'name is required and must be a non-empty string.',
				FailureCode::InvalidArgument->value,
			));
		}

		$loaded = $this->guard->forWrite($dashboardId, $actor);
		if (!$loaded->isSuccess())
		{
			return $loaded;
		}

		$draft = $this->draftRule->check($loaded->getData()['dashboard'], $policy);
		if (!$draft->isSuccess())
		{
			return $draft;
		}

		return $loaded;
	}
}
