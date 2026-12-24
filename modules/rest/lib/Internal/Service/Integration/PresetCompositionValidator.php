<?php

declare(strict_types=1);

namespace Bitrix\Rest\Internal\Service\Integration;

use Bitrix\Rest\Internal\Exception\Integration\IntegrationRefusalException;
use Bitrix\Rest\Preset\Data\Element;

class PresetCompositionValidator
{
	public function ensureAllowed(array $presetData, array $presetFlags): void
	{
		$options = $presetData['OPTIONS'] ?? [];
		$options = is_array($options) ? $options : [];

		foreach ($presetFlags as $flags)
		{
			if (!$this->isAllowed($flags, $options))
			{
				throw new IntegrationRefusalException(new IntegrationError(IntegrationError::COMPONENT_NOT_IN_PRESET));
			}
		}
	}

	private function isAllowed(array $flags, array $options): bool
	{
		foreach ($flags as $flag)
		{
			if (($options[$flag] ?? null) !== Element::VALUE_DEFAULT)
			{
				return true;
			}
		}

		return false;
	}
}
