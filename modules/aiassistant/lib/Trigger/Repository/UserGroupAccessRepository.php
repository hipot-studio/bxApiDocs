<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Trigger\Repository;

use Bitrix\Extranet\Service\ServiceContainer;
use Bitrix\Main\Loader;
use Bitrix\Main\UI\EntitySelector;
use Bitrix\Socialnetwork\Internals\Registry\UserRegistry;

class UserGroupAccessRepository
{
	private const CODE_ALL_USER = 'UA';
	private const ENTITY_ID_PROJECT = 'project';

	protected array $accessGroupsByUserId = [];

	public function getCodesForUserGroup(int $userId): array
	{
		if (array_key_exists($userId, $this->accessGroupsByUserId))
		{
			return $this->accessGroupsByUserId[$userId];
		}

		$this->accessGroupsByUserId[$userId] = [];

		if (!Loader::includeModule('socialnetwork'))
		{
			return [];
		}

		$groupIds = array_keys(UserRegistry::getInstance($userId)->getUserGroups());
		if (empty($groupIds))
		{
			return [];
		}

		$groups = EntitySelector\Converter::convertToFinderCodes(
			array_map(
				fn(int $groupId) => [self::ENTITY_ID_PROJECT, $groupId],
				$groupIds
			)
		);
		if (empty($groups))
		{
			return [];
		}

		if (Loader::includeModule('extranet') && !ServiceContainer::getInstance()->getCollaberService()->isCollaberById($userId))
		{
			$groups[] = self::CODE_ALL_USER;
		}

		$this->accessGroupsByUserId[$userId] = $groups;

		return $groups;
	}
}
