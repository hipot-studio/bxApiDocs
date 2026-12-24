<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Config;


class Configuration implements ReadableManager, WritableManager
{
	private ConfigurationsManager $configurationsManager;
	private OptionsManager $optionsManager;

	public function __construct(ConfigurationsManager $configurationsManager, OptionsManager $optionsManager)
	{
		$this->configurationsManager = $configurationsManager;
		$this->optionsManager = $optionsManager;
	}

	public function getValue(string $code): mixed
	{
		$optionsValue = $this->optionsManager->getValue($code);
		$settingsValue = $this->configurationsManager->getValue($code);

		return $this->mergeValues($settingsValue, $optionsValue);
	}

	public function setValue(string $code, mixed $value): void
	{
		$this->optionsManager->setValue($code, $value);
	}

	private function mergeValues($settingsValue, $optionsValue): mixed
	{
		if (is_array($settingsValue) && is_array($optionsValue))
		{
			return array_replace_recursive($settingsValue, $optionsValue);
		}
		if ($optionsValue !== null)
		{
			return $optionsValue;
		}

		return $settingsValue;
	}
}
