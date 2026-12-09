<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Service\TemplateBlock;

use Bitrix\Bizproc\FieldType;
use Bitrix\Bizproc\Internal\Entity\TemplateBlock\TemplateBlockDefinition;
use Bitrix\Bizproc\Internal\Service\TemplateBlock\InputAvailabilityAnalyzer;
use Bitrix\Main\Result;

final class TemplateBlockInputService
{
	/**
	 * Checks shared input references against every control entry that can reach their consumer.
	 *
	 * @param array $definition Saved block definition.
	 * @return Result Reachability and addressed input scope issues.
	 */
	public static function validateAvailability(array $definition): Result
	{
		return (new InputAvailabilityAnalyzer())->analyze($definition);
	}

	/**
	 * Returns effective native descriptors for one control input without changing the catalog.
	 *
	 * @param array $contract Definition contract.
	 * @param string $portId Stable control input ID.
	 * @return array Input descriptors in catalog order.
	 */
	public static function forPort(array $contract, string $portId): array
	{
		$port = TemplateBlockDefinition::validateInputPort($contract, $portId);
		if (!array_key_exists('Inputs', $port))
		{
			return $contract['Inputs'];
		}
		$fields = [];
		foreach ($contract['Inputs'] as $id => $descriptor)
		{
			if (!array_key_exists($id, $port['Inputs']))
			{
				continue;
			}
			$settings = $port['Inputs'][$id];
			$descriptor['Required'] = $settings['Required'] ?? false;
			unset($descriptor['ValueDefault']);
			if (($descriptor['Type'] ?? null) !== FieldType::DOCUMENT)
			{
				unset($descriptor['Default']);
			}
			if (array_key_exists('Default', $settings))
			{
				$descriptor['ValueDefault'] = $settings['Default'];
			}
			$fields[$id] = $descriptor;
		}

		return $fields;
	}

	/** Validates compact native rule settings without building descriptors or evaluating any carriers. */
	public static function validateMaterializedRules(array $catalog, array $rules): void
	{
		foreach ($catalog as $descriptor)
		{
			if (!is_array($descriptor) || !is_string($descriptor['Type'] ?? null))
			{
				throw new \Bitrix\Main\ArgumentException('Invalid materialized input catalog', 'InputTypes');
			}
		}
		$contract = self::materializedContract($catalog, $rules);
		foreach ($contract['ControlInputs'] as $port)
		{
			TemplateBlockDefinition::validateInputPort($contract, $port['Id']);
		}
	}

	/** Returns effective descriptors for one compact native port; null keeps the legacy catalog rules. */
	public static function forMaterializedPort(array $catalog, array $rules, string $portId): array
	{
		$selected = array_key_exists($portId, $rules) ? [$portId => $rules[$portId]] : [];

		return self::forPort(self::materializedContract($catalog, $selected), $portId);
	}

	private static function materializedContract(array $catalog, array $rules): array
	{
		$ports = [];
		foreach ($rules as $portId => $settings)
		{
			if (!is_string($portId) || preg_match('/^i[0-9]+$/D', $portId) !== 1
				|| ($settings !== null && !is_array($settings)))
			{
				throw new \Bitrix\Main\ArgumentException('Invalid materialized input rules', 'InputRules');
			}
			$port = ['Id' => $portId];
			if ($settings !== null)
			{
				$port['Inputs'] = $settings;
			}
			$ports[] = $port;
		}

		return ['Inputs' => $catalog, 'ControlInputs' => $ports];
	}

	/**
	 * Collects distinct incoming control ports, including relation ports, in graph order.
	 *
	 * @param array $links Native graph links as source/target endpoint pairs.
	 * @param string $usageName Activity name of the block usage.
	 * @return array Connected input port IDs.
	 */
	public static function connectedPorts(array $links, string $usageName): array
	{
		$ports = [];
		foreach ($links as $link)
		{
			if (!is_array($link) || !is_string($link[0] ?? null) || !is_string($link[1] ?? null))
			{
				continue;
			}
			[$targetName, $targetPort] = array_pad(explode(':', $link[1], 2), 2, '');
			if (
				$targetName === $usageName
				&& preg_match('/^[^:]+:o[0-9]+$/D', $link[0]) === 1
				&& preg_match('/^i[0-9]+$/D', $targetPort) === 1
			)
			{
				$ports[$targetPort] = true;
			}
		}

		return array_keys($ports);
	}
}
