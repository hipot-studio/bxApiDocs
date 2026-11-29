<?php

namespace Bitrix\BIConnector\Internal\Services\Share;

use Bitrix\BIConnector\Access\AccessController;
use Bitrix\BIConnector\Access\ActionDictionary;
use Bitrix\BIConnector\Access\Model\DashboardAccessItem;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Type\DateTime;

/**
 * Computes the status of a public link from its stored state. The share right of every author
 * is checked once per resolver; the view rights can be loaded per author in batches by preloadAuthorAccess().
 */
class ShareStatusResolver
{
	public const STATUS_ACTIVE = 'ACTIVE';
	public const STATUS_DISABLED = 'DISABLED';
	public const STATUS_NO_RIGHT = 'NO_RIGHT';
	public const STATUS_EXPIRED = 'EXPIRED';

	/** @var array<int, bool> */
	private array $canShareByAuthor = [];

	/** @var array<string, bool> */
	private array $canAccessByAuthorDashboard = [];

	/**
	 * @param \Closure(int): bool|null $shareRightChecker Tells whether the author may share dashboards.
	 * @param \Closure(int, DashboardAccessItem): bool|null $dashboardAccessChecker
	 */
	public function __construct(
		private readonly ?\Closure $shareRightChecker = null,
		private readonly ?\Closure $dashboardAccessChecker = null,
	)
	{
	}

	/**
	 * @return string[]
	 */
	public static function getStatuses(): array
	{
		return [
			self::STATUS_ACTIVE,
			self::STATUS_DISABLED,
			self::STATUS_NO_RIGHT,
			self::STATUS_EXPIRED,
		];
	}

	/**
	 * Who switched the link off is not part of the status: the registry shows it in a column of its own.
	 */
	public function resolve(
		bool $isActive,
		int $authorId,
		DateTime $dateExpire,
		?DashboardAccessItem $dashboard,
	): string
	{
		if (!$isActive)
		{
			return self::STATUS_DISABLED;
		}

		if ($dateExpire->getTimestamp() < time())
		{
			return self::STATUS_EXPIRED;
		}

		return $this->canAuthorOpen($authorId, $dashboard) ? self::STATUS_ACTIVE : self::STATUS_NO_RIGHT;
	}

	public function canAuthorOpen(int $authorId, ?DashboardAccessItem $dashboard): bool
	{
		return $this->canAuthorShare($authorId)
			&& $dashboard !== null
			&& $this->canAuthorAccessDashboard($authorId, $dashboard)
		;
	}

	public function canAuthorShare(int $authorId): bool
	{
		if (!isset($this->canShareByAuthor[$authorId]))
		{
			$this->canShareByAuthor[$authorId] = $this->shareRightChecker
				? (bool)($this->shareRightChecker)($authorId)
				: AccessController::getInstance($authorId)->check(ActionDictionary::ACTION_BIC_DASHBOARD_SHARE)
			;
		}

		return $this->canShareByAuthor[$authorId];
	}

	/**
	 * Checks the dashboards of every author in one batch, so that resolve() and canAuthorOpen() answer from memory.
	 *
	 * @param array<int, DashboardAccessItem[]> $dashboardsByAuthor Author id => dashboards of the author's links.
	 */
	public function preloadAuthorAccess(array $dashboardsByAuthor): void
	{
		foreach ($dashboardsByAuthor as $authorId => $dashboards)
		{
			if (!$this->canAuthorShare($authorId))
			{
				continue;
			}

			$uncheckedDashboards = [];
			foreach ($dashboards as $dashboard)
			{
				if (!isset($this->canAccessByAuthorDashboard[$this->getAccessKey($authorId, $dashboard)]))
				{
					$uncheckedDashboards[$dashboard->getId()] = $dashboard;
				}
			}
			if (empty($uncheckedDashboards))
			{
				continue;
			}

			$accessibleIds = $this->dashboardAccessChecker
				? array_filter(array_map(
					fn(DashboardAccessItem $dashboard): bool => ($this->dashboardAccessChecker)($authorId, $dashboard),
					$uncheckedDashboards,
				))
				: $this->getAuthorAccessService()->getShareableDashboardIds($authorId, $uncheckedDashboards)
			;
			foreach ($uncheckedDashboards as $dashboardId => $dashboard)
			{
				$this->canAccessByAuthorDashboard[$this->getAccessKey($authorId, $dashboard)] =
					isset($accessibleIds[$dashboardId])
				;
			}
		}
	}

	/**
	 * Drops the view rights loaded so far; the share rights of the authors are kept.
	 */
	public function forgetDashboardAccess(): void
	{
		$this->canAccessByAuthorDashboard = [];
	}

	private function canAuthorAccessDashboard(int $authorId, DashboardAccessItem $dashboard): bool
	{
		$key = $this->getAccessKey($authorId, $dashboard);
		if (!isset($this->canAccessByAuthorDashboard[$key]))
		{
			$this->canAccessByAuthorDashboard[$key] = $this->dashboardAccessChecker
				? (bool)($this->dashboardAccessChecker)($authorId, $dashboard)
				: $this->getAuthorAccessService()->canStillShare($authorId, $dashboard)
			;
		}

		return $this->canAccessByAuthorDashboard[$key];
	}

	private function getAccessKey(int $authorId, DashboardAccessItem $dashboard): string
	{
		return "{$authorId}:{$dashboard->getId()}";
	}

	private function getAuthorAccessService(): ShareAuthorAccessService
	{
		return ServiceLocator::getInstance()->get('biconnector.service.shareAuthorAccess');
	}
}
