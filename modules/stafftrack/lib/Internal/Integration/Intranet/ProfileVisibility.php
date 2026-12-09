<?php

namespace Bitrix\StaffTrack\Internal\Integration\Intranet;

use Bitrix\Intranet\Service\ServiceContainer;
use Bitrix\Intranet\User\Access\Model\TargetUserModel;
use Bitrix\Intranet\User\Access\UserAccessController;
use Bitrix\Intranet\User\Access\UserActionDictionary;
use Bitrix\Main\Loader;
use Bitrix\StaffTrack\Internal\Repository\OfficeEmployeeRepository;

/**
 * Whose profile a viewer may see, by the right the office block of a profile is shown by. Intranet asks it
 * person by person, so the people are read in one batch a portion before they are asked about. Without
 * intranet nobody is visible.
 */
class ProfileVisibility
{
	/**
	 * @param int[] $userIds
	 * @return int[] those of them whose profile the viewer may see, in the order given
	 */
	public function filterVisible(int $viewerId, array $userIds): array
	{
		$visibleUserIds = [];

		foreach (array_chunk($userIds, OfficeEmployeeRepository::WRITE_CHUNK_SIZE) as $chunk)
		{
			$this->preloadProfiles($chunk);

			foreach ($chunk as $userId)
			{
				if ($this->canViewProfile($viewerId, $userId))
				{
					$visibleUserIds[] = $userId;
				}
			}
		}

		return $visibleUserIds;
	}

	/**
	 * Intranet keeps the models of the people for the process, and the right asked afterwards takes them from
	 * there instead of reading every person on its own. That spares the model only: the right still reads every
	 * person in {@see \CSocNetUser::CanProfileView}, which is handed an id.
	 *
	 * @param int[] $userIds
	 */
	protected function preloadProfiles(array $userIds): void
	{
		if (!Loader::includeModule('intranet'))
		{
			return;
		}

		foreach (ServiceContainer::getInstance()->userRepository()->findUsersByIds($userIds) as $user)
		{
			TargetUserModel::createFromUserEntity($user);
		}
	}

	protected function canViewProfile(int $viewerId, int $userId): bool
	{
		if (!Loader::includeModule('intranet'))
		{
			return false;
		}

		return UserAccessController::getInstance($viewerId)
			->check(UserActionDictionary::VIEW, TargetUserModel::createFromId($userId))
		;
	}
}
