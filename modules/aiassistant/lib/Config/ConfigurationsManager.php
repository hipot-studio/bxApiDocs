<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Config;

use Bitrix\Main\Config\Configuration;

class ConfigurationsManager implements ReadableManager
{
	private const MODULE_ID = 'aiassistant';
	private const KEY_SEPARATOR = '.';

	private ?array $configuration = null;

	public function getValue(string $code): mixed
	{
		if ($this->configuration === null)
		{
			$this->configuration = $this->getConfigurationFromSettingFile();
		}
		$keys = explode(self::KEY_SEPARATOR, $code);
		$rootKey = array_shift($keys);
		if (!isset($this->configuration[$rootKey]))
		{
			return null;
		}
		$value = $this->configuration[$rootKey];
		if (!empty($keys))
		{
			return $this->getValueByKeys($value, $keys);
		}

		return $this->normalizeSettingsValue($value);
	}

	protected function getConfigurationFromSettingFile()
	{
		return Configuration::getValue(self::MODULE_ID);
	}

	private function getValueByKeys($data, array $keys): mixed
	{
		foreach ($keys as $key)
		{
			if (is_array($data) && array_key_exists($key, $data))
			{
				$data = $data[$key];
			}
			else
			{
				return null;
			}
		}

		return $data;
	}

	private function normalizeSettingsValue(mixed $value): mixed
	{
		if (is_array($value))
		{
			foreach ($value as $k => $v)
			{
				$value[$k] = $this->normalizeSettingsValue($v);
			}

			return $value;
		}
		if (is_bool($value))
		{
			return $value ? 'Y' : 'N';
		}
		if (is_numeric($value))
		{
			return (string)$value;
		}

		return $value;
	}
}
