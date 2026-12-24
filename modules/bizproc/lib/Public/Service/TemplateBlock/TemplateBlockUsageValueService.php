<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Service\TemplateBlock;

use Bitrix\Main\Error;
use Bitrix\Main\Result;

final class TemplateBlockUsageValueService
{
	/**
	 * Returns the complete raw map of a port, or the legacy fallback when that map is absent.
	 * @param array $properties Authored usage properties with validated map shape.
	 * @param string $portId Control input ID.
	 * @return array Raw field carriers.
	 */
	public static function forPort(array $properties, string $portId): array
	{
		return array_key_exists($portId, $properties['InputValuesByPort'] ?? [])
			? $properties['InputValuesByPort'][$portId]
			: ($properties['InputValues'] ?? []);
	}

	/**
	 * Checks authored map containers without inspecting or evaluating field carriers.
	 * @param array $properties Authored usage properties.
	 * @return Result Addressed structure errors.
	 */
	public static function validateShape(array $properties): Result
	{
		$result = new Result();
		foreach (['InputValues', 'InputValuesByPort'] as $property)
		{
			if (!array_key_exists($property, $properties))
			{
				continue;
			}
			if (!self::isMap($properties[$property]))
			{
				$result->addError(self::error($property));

				continue;
			}
			if ($property === 'InputValuesByPort')
			{
				foreach ($properties[$property] as $portId => $values)
				{
					if (!self::isMap($values))
					{
						$result->addError(self::error($property . '.' . $portId, $portId));
					}
				}
			}
		}

		return $result;
	}

	/**
	 * Checks authored map structure and IDs against the complete definition catalog.
	 * @param array $properties Authored usage properties.
	 * @param array $contract Definition contract including disconnected ports and unassigned fields.
	 * @return Result Addressed structure and membership errors.
	 */
	public static function validate(array $properties, array $contract): Result
	{
		$result = self::validateShape($properties);
		if (!$result->isSuccess())
		{
			return $result;
		}
		$ports = array_fill_keys(array_column($contract['ControlInputs'] ?? [], 'Id'), true);
		$maps = ['InputValues' => $properties['InputValues'] ?? []];
		foreach ($properties['InputValuesByPort'] ?? [] as $portId => $values)
		{
			$parameter = 'InputValuesByPort.' . $portId;
			if (!isset($ports[$portId]))
			{
				$result->addError(self::error($parameter, $portId));
			}
			$maps[$parameter] = $values;
		}
		foreach ($maps as $parameter => $values)
		{
			foreach ($values as $fieldId => $value)
			{
				if (!array_key_exists($fieldId, $contract['Inputs'] ?? []))
				{
					$portId = str_starts_with($parameter, 'InputValuesByPort.') ? substr($parameter, 18) : '';
					$result->addError(self::error($parameter . '.' . $fieldId, $portId, $fieldId));
				}
			}
		}

		return $result;
	}

	/**
	 * Returns the authored field path chosen for a port.
	 * @param array $properties Authored usage properties with validated map shape.
	 * @param string $portId Control input ID.
	 * @param string $fieldId Shared input ID.
	 * @return string Authored parameter path.
	 */
	public static function parameter(array $properties, string $portId, string $fieldId): string
	{
		return (array_key_exists($portId, $properties['InputValuesByPort'] ?? [])
			? 'InputValuesByPort.' . $portId : 'InputValues') . '.' . $fieldId;
	}

	private static function isMap(mixed $value): bool
	{
		if (!is_array($value))
		{
			return false;
		}
		foreach (array_keys($value) as $key)
		{
			if (!is_string($key))
			{
				return false;
			}
		}

		return true;
	}

	private static function error(string $parameter, string $portId = '', string $fieldId = ''): Error
	{
		return new Error('Invalid template block usage values', 'TemplateBlockType', [
			'parameter' => $parameter, 'portId' => $portId, 'fieldId' => $fieldId,
		]);
	}
}
