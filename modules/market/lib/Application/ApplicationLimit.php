<?php

declare(strict_types=1);

namespace Bitrix\Market\Application;

use Bitrix\Market\Internal\Integration\Bitrix24\ApplicationLimitAdapter;
use Bitrix\Market\Internal\Integration\Bitrix24\VibePlusUpsellAdapter;

final class ApplicationLimit
{
	public const INSTALLED_LIST_URL = '/market/installed/?vibe_plus_limit=Y';

	private readonly ApplicationLimitAdapter $limitAdapter;
	private readonly VibePlusUpsellAdapter $bitrix24Adapter;

	public function __construct(
		?ApplicationLimitAdapter $limitAdapter = null,
		?VibePlusUpsellAdapter $bitrix24Adapter = null,
		private readonly ?bool $canManageApplications = null,
	)
	{
		$this->limitAdapter = $limitAdapter ?? new ApplicationLimitAdapter();
		$this->bitrix24Adapter = $bitrix24Adapter ?? new VibePlusUpsellAdapter();
	}

	public function getProjection(): array
	{
		$limit = $this->limitAdapter->getLimitProjection();
		$transition = $this->bitrix24Adapter->getTransitionState();
		$actions = [];

		if ($this->shouldProvideActions($limit, $transition))
		{
			try
			{
				$canManageApplications = $this->canManageApplications ?? InstalledListAccess::isAdmin();
			}
			catch (\Throwable)
			{
				$canManageApplications = false;
			}

			if ($canManageApplications)
			{
				$actions[] = [
					'type' => 'list',
					'target' => self::INSTALLED_LIST_URL,
				];
			}

			$upsellAction = $this->bitrix24Adapter->getUpsellAction();
			if ($upsellAction !== null)
			{
				$actions[] = $upsellAction;
			}
		}

		return [
			'limit' => $limit,
			'transition' => $transition,
			'actions' => $actions,
		];
	}

	/**
	 * Returns the visible limit status from an application limit projection.
	 *
	 * @param array $projection
	 * @return array|null
	 */
	public static function getUiStatus(array $projection): ?array
	{
		$limit = $projection['limit'] ?? null;
		if (!is_array($limit) || ($limit['state'] ?? null) !== 'finite')
		{
			return null;
		}

		$count = $limit['count'] ?? null;
		$limitCount = $limit['limit'] ?? null;
		if (
			!is_int($count)
			|| !is_int($limitCount)
			|| $count < 0
			|| $limitCount < 0
			|| $count < $limitCount
		)
		{
			return null;
		}

		return [
			'state' => $count === $limitCount ? 'reached' : 'exceeded',
			'count' => $count,
			'limit' => $limitCount,
		];
	}

	/**
	 * @return string[]
	 */
	public function getCountedApplicationCodes(): array
	{
		return $this->limitAdapter->getCountedApplicationCodes();
	}

	private function shouldProvideActions(array $limit, array $transition): bool
	{
		if ($limit['installationBlocked'] === true)
		{
			return true;
		}

		return
			$transition['active'] === true
			&& $transition['endsAt'] !== null
			&& $limit['state'] === 'unlimited'
			&& is_int($limit['count'])
			&& is_int($limit['configuredLimit'])
			&& $limit['configuredLimit'] >= 0
			&& $limit['count'] > $limit['configuredLimit'];
	}
}
