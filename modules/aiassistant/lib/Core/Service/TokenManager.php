<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Service;

use Bitrix\AI\Facade\Bitrix24;
use Bitrix\AiAssistant\Facade\PortalDetails;
use Bitrix\Bitrix24\Integration\AI\Enum\RegionCategory;
use Bitrix\Main\Config\Configuration;
use Bitrix\Main\Config\Option;

class TokenManager
{
	private const MODULE_ID = 'aiassistant';
	private const DEFAULT_MODEL = 'ChatGPT';
	public function getAuthorizationToken(): string
	{
		if (PortalDetails::isBox())
		{
			return 'Bearer box';
		}

		$optionsValue = Option::get(self::MODULE_ID, 'provider_keys');
		if (!empty($optionsValue))
		{
			return $this->formatToken($optionsValue);
		}

		$moduleSettings = Configuration::getValue(self::MODULE_ID);
		if (!isset($moduleSettings['provider_keys']))
		{
			throw new \RuntimeException('Provider keys are not set in module settings');
		}

		$settingsValue = $moduleSettings['provider_keys'];
		if (!empty($settingsValue))
		{
			return $this->formatToken($settingsValue);
		}

		return 'Bearer';
	}

	protected function formatToken(string|array $settingsValue): string
	{
		$token = $this->selectToken($settingsValue);

		return "Bearer {$token}";
	}

	protected function selectToken(string|array $providerKeys): ?string
	{
		if (is_string($providerKeys))
		{
			$decoded = json_decode($providerKeys, true);
			if (!is_array($decoded))
			{
				return !empty($providerKeys) ? $providerKeys : null;
			}

			$providerKeys = $decoded;
		}

		if (!is_array($providerKeys) || empty($providerKeys))
		{
			return null;
		}

		$keys = $this->selectRegionKeys($providerKeys);
		$selectedToken = $keys[self::DEFAULT_MODEL] ?? null;
		if (empty($selectedToken))
		{
			return null;
		}

		return $selectedToken;
	}

	protected function selectRegionKeys(array $providerKeys): array
	{
		//TODO Перевести на внутренний АПИ модуля
		$clientRegion = PortalDetails::getPortalZone();
		$shardZone = Bitrix24::getShardZone();
		$regionCategory = RegionCategory::tryFromRegion($clientRegion, $shardZone);

		if (isset($providerKeys[$regionCategory->value]))
		{
			return $providerKeys[$regionCategory->value];
		}

		if (isset($providerKeys[RegionCategory::Other->value]))
		{
			return $providerKeys[RegionCategory::Other->value];
		}

		throw new \RuntimeException('No provider keys found for region: ' . $regionCategory->value);
	}
}
