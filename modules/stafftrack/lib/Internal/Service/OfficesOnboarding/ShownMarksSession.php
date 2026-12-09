<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\OfficesOnboarding;

use Bitrix\Main\Application;
use Bitrix\Main\Data\LocalStorage\SessionLocalStorage;
use Bitrix\StaffTrack\Dictionary\Option;

class ShownMarksSession
{
	private const NAME = 'stafftrack_offices_onboarding_shown';

	public function has(int $userId, Option $option): bool
	{
		$shown = $this->getStorage()?->get($userId);

		return is_array($shown) && ($shown[$option->value] ?? false) === true;
	}

	public function remember(int $userId, Option $option): void
	{
		$storage = $this->getStorage();
		if ($storage === null || $userId <= 0)
		{
			return;
		}

		$shown = $storage->get($userId);
		$shown = is_array($shown) ? $shown : [];
		$shown[$option->value] = true;
		$storage->set($userId, $shown);
	}

	protected function getStorage(): ?SessionLocalStorage
	{
		$manager = Application::getInstance()->getSessionLocalStorageManager();

		return $manager->isReady() ? $manager->get(self::NAME) : null;
	}
}
