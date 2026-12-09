<?php

declare(strict_types=1);

namespace Bitrix\Disk\Document\OnlyOffice\Cloud;

use Bitrix\Main\Config\Configuration;

final class RegionalProxyServers
{
	public function forRegion(?string $region): ?array
	{
		$region = strtolower(trim((string)$region));
		if ($region === '')
		{
			return null;
		}

		foreach ([Configuration::getInstance(), Configuration::getInstance('disk')] as $configuration)
		{
			$settings = $configuration->get('b24documents');
			if (!is_array($settings) || !is_array($settings['regionalProxyServers'] ?? null))
			{
				continue;
			}

			$servers = $this->normalizeServers($settings['regionalProxyServers'][$region] ?? null);
			if ($servers !== null)
			{
				return $servers;
			}
		}

		return null;
	}

	private function normalizeServers(mixed $servers): ?array
	{
		if (!is_array($servers) || $servers === [])
		{
			return null;
		}

		$result = [];
		foreach ($servers as $server)
		{
			if (!is_array($server))
			{
				return null;
			}

			$proxy = $server['proxy'] ?? null;
			$region = $server['region'] ?? null;
			if (!is_string($proxy) || preg_match('/\A[a-z0-9.-]+(?::\d{1,5})?\z/i', $proxy) !== 1)
			{
				return null;
			}
			if ($region !== null && !is_string($region))
			{
				return null;
			}

			$result[] = ['proxy' => $proxy, 'region' => $region];
		}

		return $result;
	}
}
