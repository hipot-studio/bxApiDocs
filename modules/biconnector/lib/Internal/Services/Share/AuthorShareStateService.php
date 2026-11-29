<?php

namespace Bitrix\BIConnector\Internal\Services\Share;

use Bitrix\BIConnector\Access\Model\DashboardAccessItem;
use Bitrix\BIConnector\Integration\Superset\Model\SupersetDashboardTable;
use Bitrix\BIConnector\Internal\Entity\SupersetDashboardShare;
use Bitrix\BIConnector\Internal\Repository\SupersetDashboardShareBanRepository;
use Bitrix\BIConnector\Internal\Repository\SupersetDashboardShareRepository;
use Bitrix\BIConnector\Superset\Dashboard\UrlParameter\ScopeValueValidator;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\UserTable;

/**
 * State of the author's own links for the share popup and the reports list column.
 */
class AuthorShareStateService
{
	private readonly ShareAuthorAccessService $authorAccessService;

	public function __construct(
		private readonly SupersetDashboardShareRepository $repository,
		private readonly SupersetDashboardShareBanRepository $banRepository,
		?ShareAuthorAccessService $authorAccessService = null,
	)
	{
		$this->authorAccessService = $authorAccessService
			?? ServiceLocator::getInstance()->get('biconnector.service.shareAuthorAccess')
		;
	}

	/**
	 * States of the author's own links to several dashboards, read in batches: the links, the dashboards, their
	 * URL parameters and the view rights of the author, plus a provider check of the scope value of the links
	 * with saved values.
	 * isActive tells whether a guest opens the link now: the link is in effect, the author still has SHARE and
	 * VIEW on the dashboard and the saved values are still available to the author.
	 *
	 * @param int[] $dashboardIds
	 * @param bool $withControlState Whether to report the ban and the switch-off by an administrator.
	 * @return array<int, array{
	 *     isActive: bool,
	 *     password: string,
	 *     dateExpireTimestamp: int,
	 *     isBanned?: bool,
	 *     disabledByAdmin?: ?array{id: int, name: string, dateTimestamp: ?int},
	 * }> Dashboard id => state; dashboards without the author's link are absent.
	 */
	public function getStates(array $dashboardIds, int $userId, bool $withControlState): array
	{
		$shares = $this->repository->getByDashboardIdsAndUser($dashboardIds, $userId);
		if (empty($shares))
		{
			return [];
		}

		$openableIds = $this->getOpenableDashboardIds($shares, $userId);

		$states = [];
		foreach ($shares as $dashboardId => $share)
		{
			$states[$dashboardId] = [
				'isActive' => isset($openableIds[$dashboardId]),
				'password' => $share->getPassword(),
				'dateExpireTimestamp' => $share->getDateExpire()->getTimestamp(),
			];
		}

		if (!$withControlState)
		{
			return $states;
		}

		$bannedIds = array_flip($this->banRepository->getBannedDashboardIds(array_keys($shares)));
		$adminNames = $this->getUserNames(array_filter(array_map(
			fn(SupersetDashboardShare $share) => $this->getAdminDisablerId($share),
			$shares,
		)));

		foreach ($shares as $dashboardId => $share)
		{
			$adminId = $this->getAdminDisablerId($share);
			$states[$dashboardId]['isBanned'] = isset($bannedIds[$dashboardId]);
			$states[$dashboardId]['disabledByAdmin'] = $adminId === null ? null : [
				'id' => $adminId,
				'name' => $adminNames[$adminId] ?? '',
				'dateTimestamp' => $share->getEffectiveDateDisabled()?->getTimestamp(),
			];
		}

		return $states;
	}

	/**
	 * @param array<int, SupersetDashboardShare> $shares
	 * @return array<int, true>
	 */
	private function getOpenableDashboardIds(array $shares, int $userId): array
	{
		$validShares = array_filter($shares, static fn(SupersetDashboardShare $share) => $share->isValid());
		if (empty($validShares))
		{
			return [];
		}

		$dashboards = SupersetDashboardTable::getList([
			'select' => ['ID', 'TYPE', 'STATUS'],
			'filter' => ['@ID' => array_keys($validShares)],
		])->fetchCollection();

		$sharesWithValues = array_filter(
			$validShares,
			static fn(SupersetDashboardShare $share) => !empty($share->getUrlParameterValues()),
		);
		if (!empty($sharesWithValues))
		{
			$dashboards->fillUrlParams();
		}

		$accessItems = [];
		foreach ($dashboards as $dashboard)
		{
			$accessItems[] = DashboardAccessItem::createFromArray([
				'ID' => $dashboard->getId(),
				'TYPE' => $dashboard->getType(),
				'STATUS' => $dashboard->getStatus(),
			]);
		}
		$shareableIds = $this->authorAccessService->getShareableDashboardIds($userId, $accessItems);

		$authorValidator = new ScopeValueValidator($userId);
		$openableIds = [];
		foreach ($dashboards as $dashboard)
		{
			$dashboardId = $dashboard->getId();
			if (!isset($shareableIds[$dashboardId]))
			{
				continue;
			}

			$share = $validShares[$dashboardId];
			if (
				isset($sharesWithValues[$dashboardId])
				&& $this->authorAccessService->resolveUrlParameterValues($share, $dashboard, $authorValidator) === null
			)
			{
				continue;
			}

			$openableIds[$dashboardId] = true;
		}

		return $openableIds;
	}

	private function getAdminDisablerId(SupersetDashboardShare $share): ?int
	{
		return $share->isDisabledByAdmin() ? $share->getDisabledById() : null;
	}

	/**
	 * @param int[] $userIds
	 * @return array<int, string> Not escaped.
	 */
	private function getUserNames(array $userIds): array
	{
		$userIds = array_values(array_unique($userIds));
		if (empty($userIds))
		{
			return [];
		}

		$users = UserTable::getList([
			'select' => ['ID', 'NAME', 'LAST_NAME', 'SECOND_NAME', 'LOGIN', 'EMAIL'],
			'filter' => ['@ID' => $userIds],
		]);

		$nameFormat = \CSite::GetNameFormat(false);
		$names = [];
		while ($user = $users->fetch())
		{
			$names[(int)$user['ID']] = \CUser::FormatName($nameFormat, $user, true, false);
		}

		return $names;
	}
}
