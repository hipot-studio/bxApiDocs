<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Integration\Bitrix24;

use Bitrix\Main\Loader;

final class PortalTariffProvider
{
	public static function normalizeCode(string $code): string
	{
		if (!Loader::includeModule('bitrix24'))
		{
			throw new \RuntimeException('The bitrix24 module is required to normalize portal tariffs');
		}

		$code = strtolower($code);
		if (!in_array($code, \CBitrix24::ALL_EDITIONS, true))
		{
			throw new \InvalidArgumentException('Unknown portal tariff code');
		}

		return $code;
	}

	public static function getFamily(string $code): string
	{
		$code = self::normalizeCode($code);
		if (str_ends_with($code, '_vibe'))
		{
			$code = substr($code, 0, -strlen('_vibe'));
		}

		$family = preg_replace('/_?[0-9]+$/D', '', $code);

		return $family === 'entholding' ? 'ent' : $family;
	}
}
