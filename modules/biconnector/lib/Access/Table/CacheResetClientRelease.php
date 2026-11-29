<?php

namespace Bitrix\BIConnector\Access\Table;

final class CacheResetClientRelease
{
	private static ?\Closure $override = null;

	public static function release(): bool
	{
		if (self::$override !== null)
		{
			return (self::$override)() === true;
		}

		if (PHP_SAPI === 'cli')
		{
			return true;
		}

		if (function_exists('fastcgi_finish_request'))
		{
			fastcgi_finish_request();

			return true;
		}

		return headers_sent() && self::hasContentLengthHeader();
	}

	private static function hasContentLengthHeader(): bool
	{
		foreach (headers_list() as $header)
		{
			if (stripos($header, 'content-length:') === 0)
			{
				return true;
			}
		}

		return false;
	}
}
