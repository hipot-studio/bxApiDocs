<?php

namespace Bitrix\Market;

use Bitrix\Market\Application\ApplicationLimit;
use Bitrix\Main\Localization\Loc;
use Bitrix\Market\Infrastructure\Menu\MenuApplicationAdapter;
use Bitrix\Rest\Marketplace\Client;
use CRestUtil;

class Menu
{
	private const PARAM_DATASET = 'DATASET';
	private const PARAM_LOAD_CONTENT = 'LOAD_CONTENT';
	private const PARAM_IGNORE_AUTOBINDING = 'IGNORE_AUTOBINDING';

	public static function getList(): array
	{
		$menu = [];

		if (CRestUtil::isAdmin()) {
			$projection = (new ApplicationLimit())->getProjection();
			$menu[] = self::createInstalledListItem(ApplicationLimit::getUiStatus($projection));

			$numUpdates = Client::getAvailableUpdateNum();
			if ($numUpdates > 0) {
				$menu[] = self::getItem(
					Loc::getMessage('MARKET_MENU_REQUIRE_UPDATE', ['#NUM_UPDATES#' => $numUpdates]),
					SITE_DIR . 'market/installed/?updates=Y',
					[
						self::PARAM_DATASET => [
							self::PARAM_LOAD_CONTENT => 'list',
							self::PARAM_IGNORE_AUTOBINDING => 'true',
						],
						'NEED_UPDATE_LIST' => 'Y',
					],
				);
			}
		}

		$menu[] = self::getItem(
			Loc::getMessage('MARKET_MENU_MY_REVIEWS'),
			SITE_DIR . 'market/reviews/',
		);

		$apps = self::getInstalledApps();
		if (!empty($apps)) {
			$menu[] = self::getItem(
				'',
				'',
				[
					'DELIMITER' => 'Y',
				],
			);

			foreach ($apps as $app) {
				$menu[] = $app;
			}
		}

		return $menu;
	}

	private static function createInstalledListItem(?array $applicationLimitStatus): array
	{
		$params = [
			self::PARAM_DATASET => [
				self::PARAM_LOAD_CONTENT => 'list',
				self::PARAM_IGNORE_AUTOBINDING => 'true',
			],
			'INSTALLED_LIST' => 'Y',
		];
		if ($applicationLimitStatus !== null)
		{
			$params['APPLICATION_LIMIT_STATUS'] = $applicationLimitStatus;
		}

		return self::getItem(
			Loc::getMessage('MARKET_MENU_INSTALLED_APPS'),
			SITE_DIR . 'market/installed/',
			$params,
		);
	}

	private static function getItem(string $name, string $path, array $params = []): array
	{
		return [
			'NAME' => $name,
			'PATH' => $path,
			'PARAMS' => $params,
		];
	}

	public static function getInstalledApps(int $filterAppId = 0): array
	{
		global $USER;

		return (new MenuApplicationAdapter())->getInstalledAppsMenuItems(
			(int)$USER->GetID(),
			$filterAppId,
		);
	}
}
