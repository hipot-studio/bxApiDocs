<?php

namespace Bitrix\BIConnector\Internal\Services\Share;

use Bitrix\BIConnector\Access\AccessController;
use Bitrix\BIConnector\Access\ActionDictionary;
use Bitrix\BIConnector\Access\Model\DashboardAccessItem;
use Bitrix\BIConnector\Access\Model\DashboardAclBatch;
use Bitrix\BIConnector\Integration\Superset\Model\SupersetDashboard;
use Bitrix\BIConnector\Internal\Entity\SupersetDashboardShare;
use Bitrix\BIConnector\Superset\Dashboard\UrlParameter;
use Bitrix\Main\Web\Json;

final class ShareAuthorAccessService
{
	public function canStillShare(int $authorId, DashboardAccessItem $dashboard): bool
	{
		$accessController = AccessController::getInstance($authorId);

		return $accessController->check(ActionDictionary::ACTION_BIC_DASHBOARD_SHARE)
			&& $accessController->check(ActionDictionary::ACTION_BIC_DASHBOARD_VIEW, $dashboard)
		;
	}

	/**
	 * The batch form of canStillShare(): the VIEW rights of the author are loaded per chunk of dashboards.
	 *
	 * @param DashboardAccessItem[] $dashboards
	 * @return array<int, true> Dashboard id => true for the dashboards the author may still share.
	 */
	public function getShareableDashboardIds(int $authorId, array $dashboards): array
	{
		$accessController = AccessController::getInstance($authorId);
		if (empty($dashboards) || !$accessController->check(ActionDictionary::ACTION_BIC_DASHBOARD_SHARE))
		{
			return [];
		}

		$uniqueDashboards = [];
		foreach ($dashboards as $dashboard)
		{
			$uniqueDashboards[$dashboard->getId()] ??= $dashboard;
		}

		$batch = new DashboardAclBatch($authorId);
		$shareableIds = [];
		foreach (array_chunk($uniqueDashboards, DashboardAclBatch::CHUNK_SIZE, true) as $chunk)
		{
			$batch->useIds(array_keys($chunk));
			foreach ($chunk as $dashboardId => $dashboard)
			{
				if ($this->canView($accessController, $dashboard, $batch))
				{
					$shareableIds[$dashboardId] = true;
				}
			}
		}

		return $shareableIds;
	}

	public function resolveUrlParameterValues(
		SupersetDashboardShare $share,
		SupersetDashboard $dashboard,
		?UrlParameter\ScopeValueValidator $authorValidator = null,
	): ?array
	{
		$authorId = (int)$share->getCreatedById();
		if ($authorValidator?->getUserId() !== $authorId)
		{
			$authorValidator = new UrlParameter\ScopeValueValidator($authorId);
		}

		$result = $authorValidator->normalize(
			(new UrlParameter\Service($dashboard))->getUrlParameters(),
			$this->decodeStoredValues($share->getUrlParameterValues()),
		);

		return $result->isSuccess() ? $result->getData()['urlParams'] : null;
	}

	private function decodeStoredValues(?string $json): array
	{
		if (empty($json))
		{
			return [];
		}

		try
		{
			$values = Json::decode($json);
		}
		catch (\Exception)
		{
			return [];
		}

		return is_array($values) ? $values : [];
	}

	private function canView(
		AccessController $accessController,
		DashboardAccessItem $dashboard,
		DashboardAclBatch $batch,
	): bool
	{
		return $batch->isLegacy()
			? $accessController->check(ActionDictionary::ACTION_BIC_DASHBOARD_VIEW, $dashboard)
			: $accessController->checkWithDashboardBatch($dashboard, $batch)
		;
	}
}
