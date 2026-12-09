<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\TemplateBlock;

use Bitrix\Bizproc\Internal\Entity\TemplateBlock\TemplateBlockDefinitionCollection;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\Localization\Loc;

final class TemplateBlockErrorLocator
{
	public function locate(array $template, array $errors): array
	{
		try
		{
			$definitions = TemplateBlockDefinitionCollection::fromTemplate($template);
		}
		catch (ArgumentException)
		{
			return $errors;
		}
		$usages = $this->collectUsages($template);
		foreach ($errors as &$error)
		{
			$name = $error['activityName'] ?? null;
			$location = is_string($name) ? TemplateBlockNames::locate($name, array_keys($usages)) : null;
			if ($location === null)
			{
				continue;
			}
			$usage = $usages[$location['usage']];
			$definitionId = (string)($usage['Properties']['DefinitionId'] ?? '');
			$definition = $definitions->get($definitionId);
			$inner = $definition === null ? null : $this->findActivity($definition->getChildren(), $location['inner']);
			if ($inner === null)
			{
				continue;
			}
			$error['activityName'] = $location['usage'];
			$error['innerActivityName'] = $location['inner'];
			$error['templateBlockId'] = $definitionId;
			$error['message'] = Loc::getMessage('BIZPROC_TEMPLATE_BLOCK_ERROR_PREFIX', [
				'#USAGE#' => $this->title($usage),
				'#INNER#' => $this->title($inner),
			]) . ($error['message'] ?? '');
		}
		unset($error);

		return $errors;
	}

	private function collectUsages(array $activities): array
	{
		$usages = [];
		foreach ($activities as $activity)
		{
			if (!is_array($activity))
			{
				continue;
			}
			if (($activity['Type'] ?? '') === 'NodeSubWorkflowActivity' && is_string($activity['Name'] ?? null))
			{
				$usages[$activity['Name']] = $activity;
			}
			if (is_array($activity['Children'] ?? null))
			{
				$usages += $this->collectUsages($activity['Children']);
			}
		}

		return $usages;
	}

	private function findActivity(array $children, string $name): ?array
	{
		foreach ($children as $child)
		{
			if ($child['Name'] === $name)
			{
				return $child;
			}
			$found = $this->findActivity($child['Children'] ?? [], $name);
			if ($found !== null)
			{
				return $found;
			}
		}

		return null;
	}

	private function title(array $activity): string
	{
		$title = $activity['Properties']['Title'] ?? null;

		return is_string($title) ? $title : (string)$activity['Name'];
	}
}
