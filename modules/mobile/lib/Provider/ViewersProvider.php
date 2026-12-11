<?php

namespace Bitrix\Mobile\Provider;

use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Loader;
use Bitrix\Main\UI\PageNavigation;
use Bitrix\Socialnetwork\Item\ContentView\UserListService;
use Bitrix\Socialnetwork\Item\UserContentView;
use Closure;

class ViewersProvider
{
	private ?PageNavigation $pageNavigation;
	private ?UserListService $userListService;
	/** @var Closure(int[]): CommonUserDto[]|null */
	private ?Closure $userLoader;

	/**
	 * @param PageNavigation|null $pageNavigation
	 * @param UserListService|null $userListService reads the viewers behind the access check of socialnetwork
	 * @param Closure(int[]): CommonUserDto[]|null $userLoader
	 */
	public function __construct(
		?PageNavigation $pageNavigation = null,
		?UserListService $userListService = null,
		?Closure $userLoader = null,
	)
	{
		$this->pageNavigation = $pageNavigation;
		$this->userListService = $userListService;
		$this->userLoader = $userLoader;
	}

	public function getViewersData(string $entityType, int $entityId, ?int $page = null, ?int $actorId = null): array
	{
		$result = [
			'items' => [],
			'users' => [],
		];

		if (!Loader::includeModule('socialnetwork'))
		{
			return $result;
		}

		$actorId ??= (int)CurrentUser::get()->getId();
		$currentPage = $this->getCurrentPage($page);

		$viewers = $this->getUserListService()->getUserList("$entityType-$entityId", $actorId, $currentPage);

		$userIds = [];
		$hiddenUserIds = [];
		if (isset($viewers['items']) && is_array($viewers['items']))
		{
			foreach ($viewers['items'] as $item)
			{
				$clientOffset = \CTimeZone::GetOffset();
				$serverTime = strtotime($item['DATE_VIEW']);
				$clientTime = $serverTime - $clientOffset;

				$userIds[] = (int) $item['ID'];
				if (($item['PUBLIC_MODE'] ?? true) === false)
				{
					$hiddenUserIds[(int)$item['ID']] = true;
				}

				$result['items'][] = [
					'entityType' => $entityType,
					'entityId' => $entityId,
					'id' => (int)$item['ID'],
					'viewTimestamp' => $clientTime,
				];
			}
		}

		if (empty($userIds))
		{
			return $result;
		}

		$users = $this->loadUsers($userIds);
		foreach ($users as $user)
		{
			if (isset($hiddenUserIds[$user->id]))
			{
				$user = $this->restrictUserCard($user);
			}

			$result['users'][] = $user;
		}

		return $result;
	}

	private function getUserListService(): UserListService
	{
		return $this->userListService ??= ServiceLocator::getInstance()->get(UserListService::class);
	}

	/**
	 * @param int[] $userIds
	 * @return CommonUserDto[]
	 */
	private function loadUsers(array $userIds): array
	{
		if ($this->userLoader === null)
		{
			return UserRepository::getByIds($userIds);
		}

		return ($this->userLoader)($userIds);
	}

	/**
	 * A viewer hidden from the current user by the extranet isolation is shown by the web only with the name and
	 * the photo, without the link to the profile.
	 */
	private function restrictUserCard(CommonUserDto $user): CommonUserDto
	{
		return new CommonUserDto(
			id: $user->id,
			name: $user->name,
			lastName: $user->lastName,
			secondName: $user->secondName,
			fullName: $user->fullName,
			avatarSizeOriginal: $user->avatarSizeOriginal,
			avatarSize100: $user->avatarSize100,
		);
	}

	public static function setUserContentView(string $entityType, int $entityId, int $userId): void
	{
		if (!Loader::includeModule('socialnetwork'))
		{
			return;
		}

		$viewParams = [
			'xmlIdList' => [
				[
					'xmlId' => "$entityType-$entityId",
					'save' => 'Y',
				],
			],
			'userId' => $userId,
		];

		UserContentView::set($viewParams);
	}

	private function getCurrentPage(?int $page): int
	{
		if ($page !== null)
		{
			return $page;
		}

		if ($this->pageNavigation !== null)
		{
			return $this->pageNavigation->getCurrentPage();
		}

		return 1;
	}
}