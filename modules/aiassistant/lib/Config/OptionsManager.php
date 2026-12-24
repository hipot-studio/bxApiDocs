<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Config;

use Bitrix\Main\Config\Option;

class OptionsManager implements ReadableManager, WritableManager
{
	private const MODULE_ID = 'aiassistant';
	private const KEY_SEPARATOR = '.';

	protected function getOption()
	{
		return new Option();
	}

	public function getValue(string $code): mixed
	{
		$exactValue = $this->getOption()->get(self::MODULE_ID, $code);
		if ($exactValue !== null && $exactValue !== '')
		{
			$json = json_decode($exactValue, true);
			if (json_last_error() === JSON_ERROR_NONE && is_array($json))
			{
				return $json;
			}

			return $exactValue;
		}

		$keys = explode(self::KEY_SEPARATOR, $code);
		$rootKey = array_shift($keys);
		$value = $this->getOption()->get(self::MODULE_ID, $rootKey);
		if ($value === null || $value === '')
		{
			return null;
		}
		$json = json_decode($value, true);
		if (json_last_error() === JSON_ERROR_NONE && is_array($json))
		{
			if (empty($keys))
			{
				return $json;
			}

			return $this->getValueByKeys($json, $keys);
		}
		if (!empty($keys))
		{
			return null;
		}

		return $value;
	}

	public function setValue(string $code, mixed $value): void
	{
		$keys = explode(self::KEY_SEPARATOR, $code);
		$rootKey = array_shift($keys);
		$current = $this->getValue($rootKey);
		$currentArr = is_array($current) ? $current : [];
		if (!empty($keys))
		{
			$data = $currentArr;
			$ref = &$data;
			foreach ($keys as $k)
			{
				if (!isset($ref[$k]) || !is_array($ref[$k]))
				{
					$ref[$k] = [];
				}
				$ref = &$ref[$k];
			}
			$ref = $value;
			$toSave = $data;
		}
		else
		{
			$toSave = $value;
		}
		if (is_array($toSave))
		{
			$this->getOption()->set(self::MODULE_ID, $rootKey, json_encode($toSave, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
		}
		else
		{
			$this->getOption()->set(self::MODULE_ID, $rootKey, $toSave);
		}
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
}
