<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Integration\Main\EventHandler;

use Bitrix\Main\Application;
use Bitrix\Main\Context;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\HttpRequest;
use Bitrix\Main\UI\Extension;
use Bitrix\StaffTrack\Feature;
use Bitrix\StaffTrack\Internal\Integration\Intranet\UserService;

class WebPresenceEpilogHandler
{
	public const LOADER_EXTENSION = 'stafftrack.web-presence-loader';
	public const APP_EXTENSION = 'stafftrack.web-presence';

	public static function onEpilog(): void
	{
		try
		{
			static::create()->handle();
		}
		catch (\Throwable $exception)
		{
			Application::getInstance()->getExceptionHandler()->writeToLog($exception);
		}
	}

	public function handle(): void
	{
		if ($this->shouldLoadLoader())
		{
			$this->loadLoader();
		}
	}

	protected static function create(): self
	{
		return new self();
	}

	protected function shouldLoadLoader(): bool
	{
		if ((defined('BX_MOBILE') && BX_MOBILE === true) || $this->isAdminSectionOrAjax())
		{
			return false;
		}

		$userId = $this->getCurrentUserId();

		return $userId > 0
			&& $this->isWebPresenceFlagEnabled()
			&& $this->isGeoFeaturesAvailableByRegion()
			&& $this->isOfficesFlagEnabled()
			&& $this->isSignalEnabled()
			&& $this->isGeoEncryptionAvailable()
			&& $this->isIntranetUser($userId)
		;
	}

	protected function isAdminSectionOrAjax(): bool
	{
		if (defined('ADMIN_SECTION') && ADMIN_SECTION === true)
		{
			return true;
		}

		$request = Context::getCurrent()?->getRequest();

		if (!$request instanceof HttpRequest)
		{
			return true;
		}

		return $request->isAdminSection() || $request->isAjaxRequest();
	}

	protected function getCurrentUserId(): int
	{
		return (int)CurrentUser::get()->getId();
	}

	protected function isIntranetUser(int $userId): bool
	{
		return UserService::isIntranetUser($userId);
	}

	protected function isWebPresenceFlagEnabled(): bool
	{
		return Feature::isWebPresenceFlagEnabled();
	}

	protected function isGeoFeaturesAvailableByRegion(): bool
	{
		return Feature::isGeoFeaturesAvailableByRegion();
	}

	protected function isOfficesFlagEnabled(): bool
	{
		return Feature::isOfficesFlagEnabled();
	}

	protected function isSignalEnabled(): bool
	{
		return Feature::isOfficePresenceSignalEnabled();
	}

	protected function isGeoEncryptionAvailable(): bool
	{
		return Feature::isGeoEncryptionAvailable();
	}

	protected function loadLoader(): void
	{
		Extension::load([self::LOADER_EXTENSION, self::APP_EXTENSION]);
	}
}
