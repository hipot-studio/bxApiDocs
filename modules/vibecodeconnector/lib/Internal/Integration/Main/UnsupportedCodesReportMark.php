<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Integration\Main;

use Bitrix\Main\Application;

/**
 * Cross-request mark of an unsupported access code set already written to the event log.
 */
final class UnsupportedCodesReportMark
{
	public const TTL = 86400;
	public const TABLE_ID = 'vibecodeconnector_unsupported_codes';
	private const CACHE_ID_PREFIX = 'vibecodeconnector_unsupported_codes_';

	/**
	 * Marks the set and tells whether it has to be logged: on a miss, an expired mark or a cache failure.
	 *
	 * @param string[] $codes
	 */
	public function markIfNew(array $codes): bool
	{
		$codes = array_values(array_unique($codes));
		sort($codes);
		$cacheId = self::CACHE_ID_PREFIX . md5(implode(',', $codes));

		try
		{
			$cache = Application::getInstance()->getManagedCache();
			if ($cache->read(self::TTL, $cacheId, self::TABLE_ID) && $cache->get($cacheId) === true)
			{
				return false;
			}

			$cache->set($cacheId, true);
		}
		catch (\Throwable)
		{
			return true;
		}

		return true;
	}
}
