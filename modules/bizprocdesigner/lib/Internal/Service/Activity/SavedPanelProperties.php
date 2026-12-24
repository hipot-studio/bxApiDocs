<?php

declare(strict_types=1);

namespace Bitrix\BizprocDesigner\Internal\Service\Activity;

use Bitrix\BizprocDesigner\Infrastructure\Dto\Activity\Complex\Rule\BaseSettingsExpressionDto;
use Bitrix\BizprocDesigner\Infrastructure\Enum\ConstructionType;
use Bitrix\BizprocDesigner\Internal\Integration\Bizproc\PublishedActivityReader;
use Bitrix\BizprocDesigner\Internal\Service\TemplateEditAccess;

final class SavedPanelProperties
{
	private ?array $host = null;

	public function __construct(
		private readonly int $templateId,
		private readonly string $hostName,
		private readonly int $userId,
	)
	{
	}

	public static function getConfiguratorContext(): array
	{
		return self::isSupported() ? [\CBPActivity::NODE_PANEL_SAVED_PROPERTIES => true] : [];
	}

	private static function isSupported(): bool
	{
		return defined(\CBPActivity::class . '::NODE_PANEL_SAVED_PROPERTIES');
	}

	public function restore(
		string $type,
		string $name,
		array $properties,
		array $documentType,
		bool $fromForm = false,
	): array
	{
		$class = 'CBP' . $type;
		if (
			!self::isSupported()
			|| $type === ''
			|| !\CBPRuntime::getRuntime()->includeActivityFile($type)
			|| !is_callable([$class, 'restorePanelProperties'])
		)
		{
			return $properties;
		}

		$host = $this->host ??= $this->loadHost();
		$children = $host['Children'] ?? [];
		$activity = $name === $this->hostName
			? $host
			: \CBPWorkflowTemplateLoader::findActivityByName($children, $name);
		$saved = ($activity['Name'] ?? null) === $name
			&& strcasecmp((string)($activity['Type'] ?? ''), $type) === 0
			&& is_array($activity['Properties'] ?? null)
			? $activity['Properties']
			: [];

		return $class::restorePanelProperties($properties, $saved, $documentType, $fromForm);
	}

	public function restoreRules(array $ports, array $documentType): array
	{
		foreach ($ports as &$port)
		{
			foreach ($port['ruleCards'] ?? [] as $ruleIndex => $rule)
			{
				foreach ($rule['constructions'] ?? [] as $index => $construction)
				{
					$activity = $construction['expression']['activityData'] ?? null;
					if (!is_array($activity) || !is_array($activity['Properties'] ?? null))
					{
						continue;
					}

					if (
						($construction['type'] ?? null) === ConstructionType::BASE_SETTINGS->value
						&& BaseSettingsPayload::isFormEmpty(
							BaseSettingsExpressionDto::fromArray($construction['expression']),
						)
					)
					{
						continue;
					}

					$properties = $this->restore(
						(string)($activity['Type'] ?? ''),
						(string)($activity['Name'] ?? ''),
						$activity['Properties'],
						$documentType,
					);
					$activity['Properties'] = $properties;
					$port['ruleCards'][$ruleIndex]['constructions'][$index]['expression']['activityData'] = $activity;
				}
			}
		}

		return $ports;
	}

	private function loadHost(): array
	{
		if ($this->templateId <= 0 || $this->hostName === '')
		{
			return [];
		}

		$access = new TemplateEditAccess();
		$template = $access->resolve($this->templateId);
		if ($template === null || !$access->canEdit($template, $this->userId))
		{
			return [];
		}

		return PublishedActivityReader::find($this->templateId, $this->hostName);
	}
}
