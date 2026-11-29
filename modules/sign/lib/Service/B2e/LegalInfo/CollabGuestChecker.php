<?php

namespace Bitrix\Sign\Service\B2e\LegalInfo;

use Bitrix\Extranet\Enum\User\ExtranetRole;
use Bitrix\Extranet\Service\ServiceContainer;
use Bitrix\Main\Loader;

class CollabGuestChecker
{
	public function isGuest(int $userId): bool
	{
		return Loader::includeModule('extranet')
			&& ServiceContainer::getInstance()->getExtranetUserRepository()
				->getByUserId($userId)?->getRole() === ExtranetRole::Collaber
		;
	}
}
