<?php

declare(strict_types=1);

namespace Bitrix\Mail\Integration\Intranet;

use Bitrix\Intranet\Enum\InvitationStatus;
use Bitrix\Intranet\Service\ServiceContainer;
use Bitrix\Intranet\Service\UserService as IntranetUserService;
use Bitrix\Main\Loader;

final class UserService
{
	public static function isUserFired(int $userId): bool
	{
		if (!Loader::includeModule('intranet'))
		{
			return false;
		}

		$userRepository = ServiceContainer::getInstance()->userRepository();
		$intranetUser = $userRepository->getUserById($userId);
		if ($intranetUser === null)
		{
			return false;
		}

		return $intranetUser->getInviteStatus() === InvitationStatus::FIRED;
	}

	/**
	 * An employee of the company structure who has accepted the invitation and has not left.
	 * Without the intranet module, or without humanresources that keeps the structure, nobody qualifies.
	 */
	public static function isActiveEmployee(int $userId): bool
	{
		if ($userId <= 0 || !Loader::includeModule('intranet') || !Loader::includeModule('humanresources'))
		{
			return false;
		}

		$intranetUser = ServiceContainer::getInstance()->userRepository()->getUserById($userId);

		return $intranetUser !== null
			&& $intranetUser->getInviteStatus() === InvitationStatus::ACTIVE
			&& $intranetUser->isIntranet()
		;
	}

	public static function getAdminUserIds(): array
	{
		if (!Loader::includeModule('intranet'))
		{
			return [];
		}

		return (new IntranetUserService())->getAdminUserIds();
	}
}

