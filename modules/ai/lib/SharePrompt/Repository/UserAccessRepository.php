<?php declare(strict_types=1);

namespace Bitrix\AI\SharePrompt\Repository;

use Bitrix\AI\BaseRepository;
use Bitrix\AI\Container;
use Bitrix\AI\Integration\Socialnetwork\GroupService;
use Bitrix\AI\SharePrompt\Service\ShareService;
use Bitrix\Extranet\Contract\Service\CollaberService;
use Bitrix\Extranet\Service\ServiceContainer;
use Bitrix\Main\Loader;
use Bitrix\Main\ORM\Query\Filter\ConditionTree;
use Bitrix\Main\UserAccessTable;

class UserAccessRepository extends BaseRepository
{
	protected array $accessGroupsByUserId = [];

	public const CODE_ALL_USER = 'UA';

	public function getAccessConditionsForUser(int $userId, string $prefix = 'PROMPT_SHARES.'): ConditionTree
	{
		$accessConditions = (new ConditionTree())
			->logic(ConditionTree::LOGIC_OR)
			->whereIn(
				$prefix . 'ACCESS_CODE',
				UserAccessTable::query()
					->setSelect(['ACCESS_CODE'])
					->where('USER_ID', $userId)
			);

		$accessGroups = $this->getCodesForUserGroup($userId);
		if (!empty($accessGroups))
		{
			$accessConditions->whereIn($prefix . 'ACCESS_CODE', $accessGroups);
		}

		return $accessConditions;
	}

	public function getAccessConditionsForUsers(array $userList): ConditionTree
	{
		$accessConditions = (new ConditionTree())
			->logic(ConditionTree::LOGIC_OR)
			->whereIn(
				'PROMPT_SHARES.ACCESS_CODE',
				UserAccessTable::query()
					->setSelect(['ACCESS_CODE'])
					->whereIn('USER_ID', $userList)
			)
		;

		$accessGroups = $this->getAccessCodesForUsers($userList);
		if (!empty($accessGroups))
		{
			$accessConditions->whereIn('PROMPT_SHARES.ACCESS_CODE', $accessGroups);
		}

		return $accessConditions;
	}

	/**
	 * Return main access codes group for users
	 *
	 * @param int[] $usersIdList
	 * @return array
	 */
	private function getAccessCodesForUsers(array $usersIdList): array
	{
		if (empty($usersIdList))
		{
			return [];
		}

		$accessGroups = [];
		foreach ($usersIdList as $userId)
		{
			if ($userId <= 0)
			{
				// The "all employees" filter item arrives as 0: FilterRequest casts its id 'all-users' to int.
				$accessGroups[] = self::CODE_ALL_USER;

				continue;
			}

			$accessGroups = array_merge(
				$accessGroups,
				$this->getCodesForUserGroup($userId)
			);
		}

		return array_unique($accessGroups);
	}

	/**
	 * Return Main Access codes group for user.
	 *
	 * Contains project codes of the user's social network groups and the "all users" code (UA).
	 * UA is granted to every user (userId > 0) except collabers, regardless of group membership.
	 */
	public function getCodesForUserGroup(int $userId): array
	{
		if (array_key_exists($userId, $this->accessGroupsByUserId))
		{
			return $this->accessGroupsByUserId[$userId];
		}

		$groups = [];
		$groupIds = $this->getGroupService()->getGroupIdsForUser($userId);
		if (!empty($groupIds))
		{
			$groups = $this->getShareService()->getProjectAccessCodes($groupIds);
		}

		if ($userId > 0 && !$this->isCollaber($userId))
		{
			$groups[] = self::CODE_ALL_USER;
		}

		$this->accessGroupsByUserId[$userId] = $groups;

		return $groups;
	}

	protected function isCollaber(int $userId): bool
	{
		return $this->isExtranetAvailable() && $this->getCollaberService()->isCollaberById($userId);
	}

	protected function isExtranetAvailable(): bool
	{
		return Loader::includeModule('extranet');
	}

	protected function getGroupService(): GroupService
	{
		return Container::init()->getItem(GroupService::class);
	}

	protected function getShareService(): ShareService
	{
		return Container::init()->getItem(ShareService::class);
	}

	protected function getCollaberService(): CollaberService
	{
		return ServiceContainer::getInstance()->getCollaberService();
	}
}
