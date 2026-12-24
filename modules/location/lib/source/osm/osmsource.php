<?php

namespace Bitrix\Location\Source\Osm;

use Bitrix\Location\Entity\Source;
use Bitrix\Location\Repository\Location\IRepository;
use Bitrix\Location\Routing\ISourceRoutingService;
use Bitrix\Location\Routing\Transport\DirectTransport;
use Bitrix\Location\Source\Osm\Api\Api;
use Bitrix\Location\StaticMap\ISourceStaticMapService;
use Bitrix\Main\ModuleManager;
use Bitrix\Main\Context;
use Bitrix\Main\Config\Option;

/**
 * Class OsmSource
 * @package Bitrix\Location\Source\Osm
 * @internal
 */
final class OsmSource extends Source
{
	public const API_PATH = '/api';

	private TokenRequester $tokenRequester;

	public function __construct()
	{
		$this->tokenRequester = (new TokenRequester())->setSource($this);
	}

	/**
	 * @inheritDoc
	 */
	public function makeRepository(): IRepository
	{
		static $result = null;

		if ($result !== null)
		{
			return $result;
		}

		$result = new Repository(
			new Api($this),
			$this
		);

		return $result;
	}

	/**
	 * @inheritDoc
	 */
	public function makeStaticMapService(): ISourceStaticMapService
	{
		return new SourceStaticMapService($this);
	}

	public function makeRoutingService(): ?ISourceRoutingService
	{
		$osrmUrl = trim((string)Option::get('location', 'routing_osrm_url', ''));
		if ($osrmUrl === '')
		{
			return null;
		}

		$vroomUrl = trim((string)Option::get('location', 'routing_vroom_url', ''));

		return new OsmRoutingService(new DirectTransport($osrmUrl, $vroomUrl === '' ? null : $vroomUrl));
	}

	/**
	 * @inheritDoc
	 */
	public function getJSParams(): array
	{
		$token = $this->getOsmToken();

		return [
			'serviceUrl' => $this->getOsmApiUrl(),
			'mapServiceUrl' => $this->getOsmMapServiceUrl(),
			'token' => $token?->getToken(),
			'useGeocodingService' => true,
			'hostName' => $this->getOsmHostName()
		];
	}

	/**
	 * @inheritDoc
	 */
	public function convertLang(string $bitrixLang): string
	{
		$langMap = [
			'br' => 'pt',	// Portuguese (Brazil)
			'la' => 'es', 	// Spanish
			'sc' => 'zh', 	// Chinese (Simplified)
			'tc' => 'zh', 	// Chinese (Traditional)
			'vn' => 'vi', 	// Vietnamese
			'ua' => 'uk',	// Ukrainian
		];

		return $langMap[$bitrixLang] ?? $bitrixLang;
	}

	/**
	 * @return string
	 */
	public function getOsmHostName(): string
	{
		if (defined('BX24_HOST_NAME') && ModuleManager::isModuleInstalled('bitrix24'))
		{
			return BX24_HOST_NAME;
		}

		return HostName::pick([
			Context::getCurrent()?->getServer()?->getHttpHost(),
			Option::get('main', 'server_name'),
			defined('SITE_SERVER_NAME') ? SITE_SERVER_NAME : null,
		]);
	}

	public function getOsmApiUrl(): ?string
	{
		$serviceUrl = $this->getOsmServiceUrl();
		if (!$serviceUrl)
		{
			return null;
		}

		return $serviceUrl . static::API_PATH;
	}

	public function getOsmServiceUrl(): ?string
	{
		return Option::get('location', 'osm_service_url');
	}

	public function getOsmMapServiceUrl(): ?string
	{
		return Option::get('location', 'osm_map_service_url');
	}

	public function getOsmToken(): ?Token
	{
		return $this->tokenRequester->getToken();
	}

	/**
	 * Returns a token to replace the one rejected by the gateway, or null if there is none yet.
	 *
	 * @param string $rejectedToken
	 * @return Token|null
	 */
	public function refreshRejectedToken(string $rejectedToken): ?Token
	{
		return $this->tokenRequester->refreshRejectedToken($rejectedToken);
	}

	/**
	 * Checks with the gateway a token that a client reports as rejected;
	 * the token is replaced only if the gateway rejects the server's own request with it.
	 *
	 * @param string $rejectedToken
	 * @return void
	 */
	public function checkRejectedToken(string $rejectedToken): void
	{
		if (
			$rejectedToken === ''
			|| $this->getOsmApiUrl() === null
			|| $this->getOsmToken()?->getToken() !== $rejectedToken
		)
		{
			return;
		}

		// On 401/403 the request replaces the token through RejectedTokenRetry
		(new Api($this))->lookup(['osm_ids' => '']);
	}

	public function isAvailable(): bool
	{
		$token = $this->tokenRequester->getToken();
		if ($token)
		{
			return true;
		}

		return !$this->tokenRequester->hasLicenseIssues();
	}
}
