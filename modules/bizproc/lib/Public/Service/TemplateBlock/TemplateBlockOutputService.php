<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Service\TemplateBlock;

use Bitrix\Bizproc\Internal\Entity\TemplateBlock\TemplateBlockDefinition;
use Bitrix\Bizproc\Internal\Service\TemplateBlock\OutputAvailabilityAnalyzer;
use Bitrix\Main\Result;
use Bitrix\Main\ArgumentException;

final class TemplateBlockOutputService
{
	/** Checks each usage output against every leading exit of its consumers. */
	public static function validateAvailability(array $template): Result
	{
		return (new OutputAvailabilityAnalyzer())->analyze($template);
	}

	/** Returns effective descriptors in output rule order without inheriting explicit sources from the catalog. */
	public static function forPort(array $contract, string $portId): array
	{
		$port = TemplateBlockDefinition::validateOutputPort($contract, $portId, purpose: 'structuralDraft');
		if (!array_key_exists('Outputs', $port))
		{
			return $contract['Outputs'];
		}
		$fields = [];
		foreach ($port['Outputs'] as $id => $settings)
		{
			$descriptor = $contract['Outputs'][$id];
			unset($descriptor['Source']);
			if (array_key_exists('Source', $settings))
			{
				$descriptor['Source'] = $settings['Source'];
			}
			$fields[$id] = $descriptor;
		}

		return $fields;
	}

	/** Validates compact native rules before any source can be executed. */
	public static function validateMaterializedRules(array $catalog, array $rules): void
	{
		foreach ($catalog as $id => $descriptor)
		{
			if (!is_string($id) || preg_match('/^Out_[0-9]+$/D', $id) !== 1
				|| !is_array($descriptor) || !is_string($descriptor['Type'] ?? null) || $descriptor['Type'] === '')
			{
				throw new ArgumentException('Invalid materialized output catalog', 'Outputs');
			}
		}
		$contract = self::materializedContract($catalog, $rules);
		foreach ($contract['ControlOutputs'] as $port)
		{
			TemplateBlockDefinition::validateOutputPort($contract, $port['Id'], purpose: 'publication');
		}
	}

	/** Returns one strict native rule; a null sentinel uses the legacy catalog sources. */
	public static function forMaterializedPort(array $catalog, array $rules, string $portId): array
	{
		$selected = array_key_exists($portId, $rules) ? [$portId => $rules[$portId]] : [];
		self::validateMaterializedRules($catalog, $selected);

		return self::forPort(self::materializedContract($catalog, $selected), $portId);
	}

	private static function materializedContract(array $catalog, array $rules): array
	{
		$ports = [];
		foreach ($rules as $portId => $settings)
		{
			if (!is_string($portId) || preg_match('/^o[0-9]+$/D', $portId) !== 1
				|| ($settings !== null && !is_array($settings)))
			{
				throw new ArgumentException('Invalid materialized output rules', 'OutputRules');
			}
			$port = ['Id' => $portId];
			if ($settings !== null)
			{
				$port['Outputs'] = $settings;
			}
			$ports[] = $port;
		}

		return ['Outputs' => $catalog, 'ControlOutputs' => $ports];
	}
}
