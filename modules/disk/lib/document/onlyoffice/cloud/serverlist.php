<?php

declare(strict_types=1);

namespace Bitrix\Disk\Document\OnlyOffice\Cloud;

use Bitrix\Disk\Document\OnlyOffice\Configuration;
use Bitrix\Disk\Internal\Service\Environment;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Main\Web\HttpClient;
use Bitrix\Main\Web\Json;

/** The list shown in the cloud Docs registration dialog, in its original order; boxes get their regional list. */
final class ServerList
{
	public static function get(bool $httpsOnly = false): Result
	{
		$result = new Result();
		$settings = \Bitrix\Main\Config\Configuration::getInstance()->get('b24documents');
		if (!empty($settings['proxyServers']))
		{
			return $result->setData(['servers' => $settings['proxyServers']]);
		}
		$environment = ServiceLocator::getInstance()->get(Environment::class);
		if (!$environment->isCloudPortal())
		{
			// The public list depends on the requesting network and offers only DE to ru and by boxes.
			$servers = (new RegionalProxyServers())->forRegion($environment->getLicenseRegion());
			if ($servers !== null)
			{
				return $result->setData(['servers' => $servers]);
			}
		}

		$url = (new Configuration())->getB24DocumentsServerListEndpoint();
		if (!$url || ($httpsOnly && parse_url($url, PHP_URL_SCHEME) !== 'https'))
		{
			return $result;
		}
		$options = ['socketTimeout' => 5, 'streamTimeout' => 5, 'version' => HttpClient::HTTP_1_1];
		if ($httpsOnly)
		{
			$options += ['disableSslVerification' => false, 'redirect' => false];
		}
		$http = new HttpClient($options);
		if ($http->get($url) === false)
		{
			return $result->addError(new Error('Server is not available.'));
		}
		if ($http->getStatus() !== 200)
		{
			return $result->addError(new Error('Server is not available. Status ' . $http->getStatus()));
		}
		try
		{
			$response = Json::decode($http->getResult());
		}
		catch (ArgumentException)
		{
			return $result->addError(new Error('Could not decode response.'));
		}
		if (empty($response['servers']) || !is_array($response['servers']))
		{
			return $result->addError(new Error('Empty server list.'));
		}

		$servers = [];
		foreach ($response['servers'] as $server)
		{
			$servers[] = ['proxy' => $server['proxy'], 'region' => $server['region'] ?? null];
		}

		return $result->setData(['servers' => $servers]);
	}
}
