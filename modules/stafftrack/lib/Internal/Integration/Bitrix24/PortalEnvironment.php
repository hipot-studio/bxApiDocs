<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Integration\Bitrix24;

use Bitrix\Main\Application;
use Bitrix\Main\Loader;
use Bitrix\Main\ModuleManager;

/**
 * The kind of the portal as bitrix24 and the license of main tell it: the cloud is the portal bitrix24 is installed
 * on, the box has no tariff to tell.
 */
class PortalEnvironment
{
	public function isCloud(): bool
	{
		return ModuleManager::isModuleInstalled('bitrix24');
	}

	/**
	 * The code of the tariff reduced by bitrix24: pro100 and pro100_vibe to pro, entholding1000 to ent.
	 */
	public function getLicenseFamily(): string
	{
		return Loader::includeModule('bitrix24') ? (string)\CBitrix24::getLicenseFamily() : '';
	}

	/**
	 * Returns true when the license of main is of a time-bound (subscription) edition.
	 *
	 * @return bool
	 */
	public function isTimeBoundEdition(): bool
	{
		return Application::getInstance()->getLicense()->isTimeBound();
	}
}
