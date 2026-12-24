<?php

namespace Bitrix\Location\Source\Osm;

/**
 * Picks the portal host name for the Bx-Location-Osm-Host header.
 * @internal
 */
final class HostName
{
	public const FALLBACK = 'localhost';

	private const HOST_PATTERN = '/^[a-z0-9.-]+$/D';
	private const IPV6_PATTERN = '/^\[[0-9a-f:.]+\]$/D';

	/**
	 * Returns the first candidate that is a valid host name after normalization, or the fallback.
	 *
	 * @param array $candidates Host names in priority order, may contain a port and non-string values.
	 * @return string
	 */
	public static function pick(array $candidates): string
	{
		foreach ($candidates as $candidate)
		{
			if (!is_string($candidate))
			{
				continue;
			}

			$host = self::normalize($candidate);
			if (self::isValid($host))
			{
				return $host;
			}
		}

		return self::FALLBACK;
	}

	private static function normalize(string $candidate): string
	{
		$host = strtolower(trim($candidate));

		if (str_starts_with($host, '['))
		{
			$portPosition = strpos($host, ']:');

			return $portPosition === false ? $host : substr($host, 0, $portPosition + 1);
		}

		// A bare IPv6 address has several colons and is not a host with a port
		if (substr_count($host, ':') === 1)
		{
			$host = strstr($host, ':', true);
		}

		return $host;
	}

	private static function isValid(string $host): bool
	{
		return
			preg_match(self::HOST_PATTERN, $host) === 1
			|| preg_match(self::IPV6_PATTERN, $host) === 1;
	}
}
