<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Guard;

use Bitrix\AiAssistant\Core\Helper\GuestUserHelper;
use Bitrix\Main\Loader;
use Bitrix\Intranet\Util;
use Bitrix\Main\LoaderException;

class IntranetGuard implements Guard
{
	/** @var array<int, bool> */
	private array $accessByUserId = [];

	public function hasAccess(?int $userId = null): bool
	{
		if (is_null($userId))
		{
			return true;
		}

		if (!array_key_exists($userId, $this->accessByUserId))
		{
			$this->accessByUserId[$userId] = $this->checkAccess($userId);
		}

		return $this->accessByUserId[$userId];
	}

	protected function checkAccess(int $userId): bool
	{
		try
		{
			if (!$this->isIntranetModuleAvailable())
			{
				return true;
			}

			if ($this->isIntranetUser($userId))
			{
				return true;
			}
		}
		catch (LoaderException)
		{
			return false;
		}

		return $this->isChatGuest($userId);
	}

	protected function isIntranetModuleAvailable(): bool
	{
		return Loader::includeModule('intranet');
	}

	protected function isIntranetUser(int $userId): bool
	{
		return Util::isIntranetUser($userId);
	}

	/**
	 * Access is granted by a proven guest flag only: an undetermined user type means no access.
	 */
	protected function isChatGuest(int $userId): bool
	{
		return GuestUserHelper::isChatGuest($userId) === true;
	}
}
