<?php
namespace Bitrix\MessageService\Providers\Edna\WhatsApp;

class RegionHelper extends \Bitrix\MessageService\Providers\Edna\RegionHelper
{
	public const API_ENDPOINT_OPTION = 'ednaru_api_url';

	public static function getApiEndPoint(): string
	{
		$override = (string)\Bitrix\Main\Config\Option::get('messageservice', self::API_ENDPOINT_OPTION, '');
		if ($override !== '')
		{
			return rtrim($override, '/') . '/';
		}

		return self::isInternational() ? Constants::API_ENDPOINT_IO : Constants::API_ENDPOINT;
	}
}
