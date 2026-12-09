<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\TemplateBlock;

use Bitrix\Bizproc\Internal\Entity\TemplateBlock\TemplateBlockDefinitionCollection;
use Bitrix\Bizproc\Public\Service\TemplateBlock\TemplateBlockInputService;

final class TemplateBlockCarryOver
{
	public function carryOver(array $template, ?array $previousTemplate, string $purpose = 'publication'): array
	{
		$properties = $template[0]['Properties'] ?? [];
		if (empty($template) || !is_array($properties))
		{
			return $template;
		}
		$previous = $previousTemplate[0]['Properties']['TemplateBlocks'] ?? [];
		if (!is_array($previous) || $previous === [])
		{
			return $template;
		}
		if (array_key_exists('TemplateBlocks', $properties))
		{
			if (!is_array($properties['TemplateBlocks']))
			{
				return $template;
			}
			$descriptionCarriedOver = false;
			foreach ($properties['TemplateBlocks'] as $id => $definition)
			{
				$previousDefinition = $previous[$id] ?? null;
				if (
					is_array($definition)
					&& is_string($definition['Id'] ?? null)
					&& !array_key_exists('Description', $definition)
					&& is_array($previousDefinition)
					&& ($definition['Id'] ?? null) === ($previousDefinition['Id'] ?? null)
					&& array_key_exists('Description', $previousDefinition)
				)
				{
					$template[0]['Properties']['TemplateBlocks'][$id]['Description'] = $previousDefinition['Description'];
					$descriptionCarriedOver = true;
				}
			}
			if ($descriptionCarriedOver)
			{
				TemplateBlockDefinitionCollection::fromTemplate($template, $purpose);
			}

			return $template;
		}
		$template[0]['Properties']['TemplateBlocks'] = $previous;
		$definitions = TemplateBlockDefinitionCollection::fromTemplate($template, $purpose);

		return $this->materializeActivities($template, $definitions);
	}

	private function materializeActivities(
		array $activities,
		TemplateBlockDefinitionCollection $definitions,
		?array $ownerLinks = null,
	): array
	{
		foreach ($activities as &$activity)
		{
			if (($activity['Type'] ?? '') === 'NodeSubWorkflowActivity')
			{
				$definitionId = (string)($activity['Properties']['DefinitionId'] ?? '');
				$definition = $definitions->get($definitionId);
				$connectedPorts = $ownerLinks === null
					? array_column($definition?->getContract()['ControlInputs'] ?? [], 'Id')
					: TemplateBlockInputService::connectedPorts($ownerLinks, $activity['Name']);
				$activity = (new TemplateBlockMaterializer())->materialize($activity, $definition, $connectedPorts);
			}
			elseif (is_array($activity['Children'] ?? null))
			{
				$activity['Children'] = $this->materializeActivities(
					$activity['Children'], $definitions, $activity['Properties']['Links'] ?? null,
				);
			}
		}
		unset($activity);

		return $activities;
	}
}
