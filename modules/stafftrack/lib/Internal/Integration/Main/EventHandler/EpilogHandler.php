<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Integration\Main\EventHandler;

use Bitrix\Main\Context;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Page\Asset;
use Bitrix\Main\Page\AssetLocation;
use Bitrix\Main\UI\Extension;
use Bitrix\StaffTrack\Internal\Integration\Extranet\SiteService;
use Bitrix\StaffTrack\Internal\Integration\Extranet\UserService;
use Bitrix\StaffTrack\Public\Command\OfficesOnboarding\EnsureStarted;
use Bitrix\StaffTrack\Public\Provider\OfficesMenuItemProvider;
use Bitrix\StaffTrack\Public\Provider\OfficesOnboardingProvider;

class EpilogHandler
{
	private const EXTENSION = 'stafftrack.offices-onboarding';
	private const SCRIPT = '<script>BX.ready(() => BX.Stafftrack?.OfficesOnboarding?.runGeneralAha?.());</script>';

	public static function onEpilog(): void
	{
		(new self())->handle();
	}

	public function handle(): void
	{
		$userId = $this->getUserId();
		if (
			$userId <= 0
			|| $this->isAdminSection()
			|| $this->isMobileApp()
			|| $this->isIframe()
			|| $this->isAjaxRequest()
			|| $this->isExtranetSite()
		)
		{
			return;
		}

		try
		{
			$this->ensureStarted();

			if (
				$this->isOfficesPage()
				|| !$this->isGeneralAhaPagePossible($userId)
				|| $this->isExtranet($userId)
				|| !$this->registerExtension()
			)
			{
				return;
			}

			$this->loadExtension();
			$this->addScript(self::SCRIPT);
		}
		catch (\Throwable $exception)
		{
			try
			{
				$this->logFailure($exception::class . ' at ' . $exception->getFile() . ':' . $exception->getLine());
			}
			catch (\Throwable)
			{
			}
		}
	}

	protected function getUserId(): int
	{
		return (int)CurrentUser::get()->getId();
	}

	protected function isAdminSection(): bool
	{
		return defined('ADMIN_SECTION') && ADMIN_SECTION === true;
	}

	protected function isMobileApp(): bool
	{
		return defined('BX_MOBILE') && BX_MOBILE === true;
	}

	protected function isIframe(): bool
	{
		return Context::getCurrent()->getRequest()->get('IFRAME') === 'Y';
	}

	protected function isAjaxRequest(): bool
	{
		return Context::getCurrent()->getRequest()->isAjaxRequest();
	}

	protected function isOfficesPage(): bool
	{
		$siteDir = defined('SITE_DIR') ? SITE_DIR : '/';

		return Context::getCurrent()->getRequest()->getRequestedPageDirectory()
			=== $siteDir . OfficesMenuItemProvider::PAGE_PATH
		;
	}

	protected function isExtranetSite(): bool
	{
		return SiteService::isExtranetSite();
	}

	protected function isExtranet(int $userId): bool
	{
		return UserService::isExtranet($userId);
	}

	protected function ensureStarted(): void
	{
		(new EnsureStarted())->execute();
	}

	protected function isGeneralAhaPagePossible(int $userId): bool
	{
		return (new OfficesOnboardingProvider())->isGeneralAhaPagePossible($userId);
	}

	protected function registerExtension(): bool
	{
		return Extension::register(self::EXTENSION);
	}

	protected function loadExtension(): void
	{
		Extension::load(self::EXTENSION);
	}

	protected function addScript(string $script): void
	{
		Asset::getInstance()->addString($script, false, AssetLocation::AFTER_JS);
	}

	protected function logFailure(string $reason): void
	{
		AddMessage2Log(static::class . ' failed to add the onboarding of offices: ' . $reason, 'stafftrack');
	}
}
