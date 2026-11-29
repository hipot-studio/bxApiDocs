<?php

declare(strict_types=1);

namespace Bitrix\Disk\Document\Vibeoffice\Cloud;

use Bitrix\Disk\Document\OnlyOffice;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\Config\Configuration;
use Bitrix\Main\Web\HttpClient;
use Bitrix\Main\Web\Json;

class DocumentProxyAddress
{
	public const CACHE_TTL = 86400;

	public function resolve(array &$journal, int $now): ?string
	{
		if (!empty($journal['proxyHost']))
		{
			return $journal['proxyHost'];
		}

		$servers = $this->primaryServers();
		if ($servers !== null)
		{
			return $this->selectHost($servers);
		}

		// The public server list depends on where the request comes from: cloud servers may get another region.
		// Cloud portals of the ru and by zones therefore use the address fixed in the settings.
		$cloudProxy = $this->cloudProxy();
		if ($cloudProxy !== null)
		{
			return $this->selectHost([['proxy' => $cloudProxy, 'region' => 'ru']]);
		}

		$cache = $journal['proxyCache'] ?? null;
		if (is_array($cache) && $now - $cache['at'] < self::CACHE_TTL)
		{
			return $cache['host'];
		}

		$endpoint = (new OnlyOffice\Configuration())->getB24DocumentsServerListEndpoint();
		if (!$endpoint)
		{
			return null;
		}

		$servers = $this->fetchServers($endpoint);
		if ($servers === null)
		{
			return null;
		}

		$host = $this->selectHost($servers);
		$journal['proxyCache'] = [
			'host' => $host,
			'at' => $now,
		];

		return $host;
	}

	protected function primaryServers(): ?array
	{
		$settings = Configuration::getInstance()->get('b24documents');
		$servers = $settings['proxyServers'] ?? null;

		return is_array($servers) && $servers !== [] ? $servers : null;
	}

	protected function cloudProxy(): ?string
	{
		$primary = Configuration::getInstance()->get('b24documents');
		$module = Configuration::getInstance('disk')->get('b24documents');
		$proxy = $primary['vibeofficeCloudProxy'] ?? $module['vibeofficeCloudProxy'] ?? null;

		return is_string($proxy) && $proxy !== '' ? $proxy : null;
	}

	protected function fetchServers(string $url): ?array
	{
		$http = new HttpClient([
			'socketTimeout' => 5,
			'streamTimeout' => 5,
			'version' => HttpClient::HTTP_1_1,
		]);
		$body = $http->get($url);
		if ($body === false || $http->getStatus() !== 200)
		{
			return null;
		}

		try
		{
			$response = Json::decode($body);
		}
		catch (ArgumentException)
		{
			return null;
		}

		return is_array($response) && is_array($response['servers'] ?? null) ? $response['servers'] : null;
	}

	private function selectHost(array $servers): ?string
	{
		foreach ($servers as $server)
		{
			if (!is_array($server) || ($server['region'] ?? null) !== 'ru')
			{
				continue;
			}

			$proxy = $server['proxy'] ?? null;
			if (!is_string($proxy) || preg_match('/\A[a-z0-9.-]+(?::\d{1,5})?\z/i', $proxy) !== 1)
			{
				return null;
			}

			return 'https://' . strtolower($proxy);
		}

		return null;
	}
}
