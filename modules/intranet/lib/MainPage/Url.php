<?php

declare(strict_types=1);

namespace Bitrix\Intranet\MainPage;

use Bitrix\Main\Context;
use Bitrix\Main\Loader;
use Bitrix\Main\ModuleManager;
use Bitrix\Main\SiteTable;
use Bitrix\Main\Web\Uri;

class Url
{
	private const MAIN_PAGE_PUBLIC_PATH = 'welcome/';

	public function getPublic(): Uri
	{
		return new Uri($this->getSiteDirectory() . self::MAIN_PAGE_PUBLIC_PATH);
	}

	private function getSiteDirectory(): string
	{
		if (ModuleManager::isModuleInstalled('bitrix24'))
		{
			return '/';
		}

		if (!Loader::includeModule('extranet') || !\CExtranet::isExtranetSite())
		{
			return SITE_DIR;
		}

		$host = Context::getCurrent()->getRequest()->getHttpHost();
		foreach (['portal', 'bitrix24'] as $wizard)
		{
			foreach (\CUtil::getSitesByWizard($wizard) as $site)
			{
				if ($site['ACTIVE'] !== 'Y')
				{
					continue;
				}

				$routeSite = SiteTable::getByDomain($host, $site['DIR'] . self::MAIN_PAGE_PUBLIC_PATH);
				if (($routeSite['LID'] ?? null) === $site['LID'])
				{
					return $site['DIR'];
				}
			}
		}

		return '/';
	}
}
