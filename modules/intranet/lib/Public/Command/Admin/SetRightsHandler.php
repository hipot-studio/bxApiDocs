<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Public\Command\Admin;

use Bitrix\Bitrix24\Integrator;
use Bitrix\Bitrix24\Public\Command\FirstAdmin\TransferAdminRoleCommand;
use Bitrix\Intranet\CurrentUser;
use Bitrix\Intranet\Internal\Integration\Bitrix24\Admin\RestrictionService;
use Bitrix\Intranet\Repository\UserRepository;
use Bitrix\Intranet\Service\UserService;
use Bitrix\Intranet\Util;
use Bitrix\Main\Error;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Result;

class SetRightsHandler
{
	public const ERROR_INTEGRATOR_FIRST_ADMIN = 'INTEGRATOR_CANNOT_BE_FIRST_ADMIN';

	public function __construct(
		private readonly UserService $userService = new UserService(),
	)
	{
	}

	public function __invoke(SetRightsCommand $command): Result
	{
		$isLimitExceeded = RestrictionService::isLimitExceeded();
		$currentUser = CurrentUser::get();
		$currentUserId = (int)$currentUser->getId();
		$result = new Result();

		$isCurrentUserFirstAdmin = $isLimitExceeded && $this->userService->isFirstAdmin($currentUserId);

		if ($isCurrentUserFirstAdmin)
		{
			$user = (new UserRepository())->getUserById($command->userId);

			if ($user === null || $user->isExternal())
			{
				return $result->addError(new Error('Failed to set admin rights'));
			}

			if (Integrator::isIntegrator($command->userId))
			{
				return $result->addError(
					new Error(
						(string)Loc::getMessage('INTRANET_ADMIN_SET_RIGHTS_INTEGRATOR_FIRST_ADMIN'),
						self::ERROR_INTEGRATOR_FIRST_ADMIN,
					),
				);
			}
		}

		if (
			Util::setAdminRights([
				'userId' => $command->userId,
				'currentUserId' => $currentUserId,
				'isCurrentUserAdmin' => $currentUser->isAdmin(),
			]) === false
		)
		{
			$result->addError(new Error('Failed to set admin rights'));

			return $result;
		}

		if ($isLimitExceeded)
		{
			if ($isCurrentUserFirstAdmin)
			{
				return (new TransferAdminRoleCommand($currentUserId, $command->userId, true))->run();
			}

			// setAdminRights() may have already revoked the current administrator's rights.
			[, $portalAdminGroupId] = Util::getGroupsId();
			$currentUserGroups = \CUser::getUserGroup($currentUserId);
			if (array_intersect([1, $portalAdminGroupId], $currentUserGroups) !== [])
			{
				return (new RemoveRightsCommand($currentUserId, $currentUserId))->run();
			}
		}

		return $result;
	}
}
