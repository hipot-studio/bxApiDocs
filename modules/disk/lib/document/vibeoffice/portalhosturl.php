<?php

namespace Bitrix\Disk\Document\Vibeoffice;

use Bitrix\Main\Config\Option;
use Bitrix\Main\Context;
use Bitrix\Main\Engine\UrlManager;
use Bitrix\Main\Web\Uri;

/**
 * The core URL manager appends the request port even when the configured server name already contains one.
 */
final class PortalHostUrl
{
	public static function getCurrent(): string
	{
		$serverName = defined('SITE_SERVER_NAME') && SITE_SERVER_NAME
			? SITE_SERVER_NAME
			: Option::get('main', 'server_name');
		if (!self::hasPort((string)$serverName))
		{
			return UrlManager::getInstance()->getHostUrl();
		}

		$scheme = Context::getCurrent()->getRequest()->isHttps() ? 'https' : 'http';
		$uri = new Uri($scheme . '://' . $serverName);

		return rtrim($uri->getLocator(), '/');
	}

	private static function hasPort(string $host): bool
	{
		$authority = explode('/', $host, 2)[0];

		return preg_match('/:\d+$/D', $authority) === 1;
	}
}
