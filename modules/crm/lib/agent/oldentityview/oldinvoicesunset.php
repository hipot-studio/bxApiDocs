<?php

namespace Bitrix\Crm\Agent\OldEntityView;

use Bitrix\Crm\Settings;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Type\Callback;

final class OldInvoiceSunset
{
	public static function run(): ?Callback
	{
		$callback = new Callback([self::class, 'run']);

		try
		{
			if (Option::get('crm', Settings\OldInvoiceSunset::ALLOW_ONLY_EXPORT_OPTION, 'N') === 'Y')
			{
				return null;
			}

			$deadline = Settings\OldInvoiceSunset::getState()['deadline'];
			if ($deadline === null || time() < $deadline)
			{
				return $callback;
			}

			Option::set('crm', Settings\OldInvoiceSunset::ALLOW_ONLY_EXPORT_OPTION, 'Y');

			return Option::get('crm', Settings\OldInvoiceSunset::ALLOW_ONLY_EXPORT_OPTION, 'N') === 'Y'
				? null
				: $callback;
		}
		catch (\Throwable)
		{
			return $callback;
		}
	}
}
