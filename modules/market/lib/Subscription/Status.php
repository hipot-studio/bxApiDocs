<?php

namespace Bitrix\Market\Subscription;

use Bitrix\Main\Application;
use Bitrix\Main\Loader;
use Bitrix\Main\ModuleManager;
use Bitrix\Market\Subscription;
use Bitrix\Rest\Marketplace\Client;
use Bitrix\Main\Type\Date;

class Status
{
	public const ACTIVE = 'A';
	public const PRE_EXPIRED = 'P';
	public const EXPIRED = 'E';
	public const NEVER_USED = 'N';
	public const NOT_EXIST = 'U';

	public const PRE_EXPIRED_DAYS = 5;

	public static function isExist(): bool
	{
		return Loader::includeModule('rest') && Client::isSubscriptionAccess();
	}

	public static function get(): string
	{
		$status = Status::NOT_EXIST;

		if (Status::isExist())
		{
			$finish = Subscription::getFinishDate();

			if (Client::isSubscriptionAvailable())
			{
				$date = (new Date())->add(Status::PRE_EXPIRED_DAYS . 'days');
				$status = ($finish > $date) ? Status::ACTIVE : Status::PRE_EXPIRED;
			}
			elseif ($finish)
			{
				$status = Status::EXPIRED;
			}
			else
			{
				$status = Status::NEVER_USED;
			}
		}

		return $status;
	}

	public static function isExpired(): bool
	{
		return in_array(Status::get(), [Status::PRE_EXPIRED, Status::EXPIRED]);
	}

	public static function getSlider(): string
	{
		return self::getAction()['code'] ?? '';
	}

	public static function getAction(): array
	{
		if (!self::isExist())
		{
			return self::createAction('');
		}

		$slider = 'limit_benefit_market';

		if (Client::isSubscriptionDemo() && Client::isSubscriptionAvailable())
		{
			$slider = 'limit_benefit_market_trial_active';
		}
		elseif (
			!ModuleManager::isModuleInstalled('bitrix24')
			&& !Client::isSubscriptionAvailable()
			&& !Trial::isAvailable()
		)
		{
			$slider = 'plus_need_trial';
		}
		elseif (
			Loader::includeModule('bitrix24')
			&& \CBitrix24::isLicenseNeverPayed()
			&& Application::getInstance()->getLicense()->getRegion() === 'ru'
		)
		{
			$slider = 'limit_market_trial_demo';
		}
		elseif (Subscription::getFinishDate() !== null)
		{
			$slider = 'limit_benefit_market_active';
		}

		return self::createAction($slider);
	}

	private static function createAction(string $code): array
	{
		return [
			'type' => $code === '' ? 'none' : 'infoHelper',
			'code' => $code,
			'url' => null,
			'openMode' => $code === '' ? 'none' : 'infoHelper',
			'params' => [],
			'analytics' => [],
		];
	}
}
