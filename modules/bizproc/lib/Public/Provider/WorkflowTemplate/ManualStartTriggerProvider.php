<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Provider\WorkflowTemplate;

use Bitrix\Bizproc\Internal\Service\Container;
use Bitrix\Bizproc\Internal\Service\WorkflowTemplate\ManualStartTemplateAvailabilityService;
use Bitrix\Bizproc\Public\Dto\ManualStartTrigger;
use Bitrix\Bizproc\Public\Service\Activity\ActivityLinkService;
use Bitrix\Bizproc\Workflow\Template\Entity\WorkflowTemplateTable;

final class ManualStartTriggerProvider
{
	private const GENERAL_MANUAL_START_TRIGGER_TYPE = 'manualstarttrigger';

	private readonly ManualStartTemplateAvailabilityService $service;

	public function __construct(?ManualStartTemplateAvailabilityService $service = null)
	{
		$this->service = $service ?? Container::instance()->getManualStartTemplateAvailabilityService();
	}

	/**
	 * @return list<ManualStartTrigger> titled by the nodes of the template body, a title shared by several
	 * triggers is followed by the first node of the trigger flow, then by the trigger name
	 */
	public function getTriggers(int $templateId): array
	{
		$rows = $this->service->getManualStartTriggers($templateId);
		if (!$rows)
		{
			return [];
		}

		$templateBody = $this->loadTemplateBody($templateId);
		$titles = array_map(
			fn (array $row): string => $this->makeTitle(
				$row['type'],
				$this->findNodeTitle($templateBody, $row['name']),
			),
			$rows,
		);
		$titles = self::appendToDuplicates(
			$titles,
			function (int $index) use ($templateBody, $rows): string {
				$firstNodeTitle = $this->findFirstNodeTitle($templateBody, $rows[$index]['name']);

				return $firstNodeTitle !== '' ? " → {$firstNodeTitle}" : '';
			},
		);
		$titles = self::appendToDuplicates($titles, static fn (int $index): string => " [{$rows[$index]['name']}]");

		return array_map(self::makeTrigger(...), $rows, $titles);
	}

	public function findTrigger(int $templateId, string $triggerName): ?ManualStartTrigger
	{
		if ($triggerName === '')
		{
			return null;
		}

		foreach ($this->service->getManualStartTriggers($templateId) as $row)
		{
			if ($row['name'] === $triggerName)
			{
				return self::makeTrigger($row, $this->makeTitle($row['type'], ''));
			}
		}

		return null;
	}

	public function isTriggerChoiceRequired(int $templateId): bool
	{
		$triggerTypes = array_map(
			static fn (array $row): string => strtolower($row['type']),
			$this->service->getManualStartTriggers($templateId),
		);

		return $triggerTypes && !in_array(self::GENERAL_MANUAL_START_TRIGGER_TYPE, $triggerTypes, true);
	}

	private static function makeTrigger(array $row, string $title): ManualStartTrigger
	{
		return new ManualStartTrigger(
			name: $row['name'],
			type: $row['type'],
			documentType: $row['documentType'],
			title: $title,
		);
	}

	/**
	 * @param list<string> $titles
	 * @param callable(int): string $makeSuffix
	 * @return list<string>
	 */
	private static function appendToDuplicates(array $titles, callable $makeSuffix): array
	{
		$titleCounts = array_count_values($titles);
		foreach ($titles as $index => $title)
		{
			if ($titleCounts[$title] > 1)
			{
				$titles[$index] = $title . $makeSuffix($index);
			}
		}

		return $titles;
	}

	private function makeTitle(string $activityType, string $nodeTitle): string
	{
		return $nodeTitle !== '' ? $nodeTitle : $this->getCatalogName($activityType);
	}

	private function getCatalogName(string $activityType): string
	{
		$name = (string)(\CBPRuntime::getRuntime()->getActivityDescription($activityType)['NAME'] ?? '');

		return $name !== '' ? $name : $activityType;
	}

	private function loadTemplateBody(int $templateId): array
	{
		$row = WorkflowTemplateTable::query()
			->setSelect(['TEMPLATE'])
			->where('ID', $templateId)
			->setLimit(1)
			->fetch()
		;

		return is_array($row['TEMPLATE'] ?? null) ? $row['TEMPLATE'] : [];
	}

	private function findNodeTitle(array $templateBody, string $nodeName): string
	{
		$node = \CBPWorkflowTemplateLoader::findActivityByName($templateBody, $nodeName);

		return is_array($node) ? (string)($node['Properties']['Title'] ?? '') : '';
	}

	private function findFirstNodeTitle(array $templateBody, string $triggerName): string
	{
		foreach ($templateBody[0]['Properties']['Links'] ?? [] as $link)
		{
			if (!is_array($link) || ActivityLinkService::parseLink((string)($link[0] ?? ''))[0] !== $triggerName)
			{
				continue;
			}

			[$nodeName] = ActivityLinkService::parseLink((string)($link[1] ?? ''));
			$node = \CBPWorkflowTemplateLoader::findActivityByName($templateBody, $nodeName);

			return is_array($node)
				? $this->makeTitle((string)($node['Type'] ?? ''), (string)($node['Properties']['Title'] ?? ''))
				: '';
		}

		return '';
	}
}
