<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Diagnostics\TemplateJournal;

use Bitrix\Bizproc\Internal\Service\WorkflowTemplate\TemplateTrackingService;
use Bitrix\Bizproc\Workflow\Template\Entity\WorkflowTemplateTable;
use Bitrix\Main\Config\Option;
use Bitrix\Main\ModuleManager;

/**
 * What the template journal page needs from the server: the template, the sample of its journal through
 * the cache, the choice of activities and the warnings about the journal settings of the portal.
 */
final class TemplateJournalService
{
	public const WARNING_PERIOD_CLAMPED = 'PERIOD_CLAMPED';
	public const WARNING_TYPE_SKIPPED = 'TYPE_SKIPPED';
	public const WARNING_PERIOD_BEYOND_CLEANUP = 'PERIOD_BEYOND_CLEANUP';
	public const WARNING_TRUNCATED = 'TRUNCATED';
	public const WARNING_NOT_CACHED = 'NOT_CACHED';
	public const WARNING_TRACKING_OFF = 'TRACKING_OFF';

	private const MODULE_ID = 'bizproc';
	private const DEFAULT_CLEANUP_DAYS = 90;
	private const CLOUD_CLEANUP_DAYS = 90;
	private const DAY_SECONDS = 86400;

	private readonly TemplateJournalReader $reader;
	private readonly JournalCache $cache;
	private readonly TemplateTrackingService $tracking;

	public function __construct(
		?TemplateJournalReader $reader = null,
		?JournalCache $cache = null,
		?TemplateTrackingService $tracking = null,
	)
	{
		$this->reader = $reader ?? new TemplateJournalReader();
		$this->cache = $cache ?? new JournalCache();
		$this->tracking = $tracking ?? new TemplateTrackingService();
	}

	/**
	 * @return array{name:string, type:string, catalog:?TemplateActivityCatalog}|null null - there is no such template
	 */
	public function open(int $templateId): ?array
	{
		// raw, so that a damaged description does not cost the name of the template
		$row = WorkflowTemplateTable::query()
			->setSelect(['ID', 'NAME', 'TYPE', 'TEMPLATE'])
			->where('ID', $templateId)
			->setLimit(1)
			->exec()
			->fetchRaw()
		;

		if (!$row)
		{
			return null;
		}

		return [
			'name' => (string)$row['NAME'],
			'type' => (string)$row['TYPE'],
			'catalog' => $this->readCatalog($row['TEMPLATE'] ?? null),
		];
	}

	public function apply(?TemplateActivityCatalog $catalog, JournalFilter $filter, bool $refresh): JournalSample
	{
		if (!$refresh)
		{
			$cached = $this->cache->get($filter);
			if ($cached)
			{
				return $cached;
			}
		}

		return $this->sample($catalog, $filter);
	}

	public function cached(JournalFilter $filter): ?JournalSample
	{
		return $this->cache->get($filter);
	}

	/**
	 * The sample for a reload of a list: the cached one, or a new reading when the sample of the filter was too
	 * large for the cache.
	 *
	 * @return JournalSample|null null - the filter was not applied lately
	 */
	public function reload(?TemplateActivityCatalog $catalog, JournalFilter $filter): ?JournalSample
	{
		$cached = $this->cache->get($filter);
		if ($cached || !$this->cache->isOversized($filter))
		{
			return $cached;
		}

		return $this->sample($catalog, $filter);
	}

	/**
	 * @param string|null $activity {@see JournalFilter::$activity}
	 * @return string[]|null null - all activities
	 */
	public function resolveActionNames(?TemplateActivityCatalog $catalog, ?string $activity): ?array
	{
		if ($activity === null)
		{
			return null;
		}

		if (str_starts_with($activity, 'name:'))
		{
			return [substr($activity, strlen('name:'))];
		}

		if (str_starts_with($activity, 'type:'))
		{
			return $catalog?->namesOfType(substr($activity, strlen('type:'))) ?? [];
		}

		return null;
	}

	/**
	 * Activities of the current version of the template, and the names the journal knows but the current
	 * version does not.
	 *
	 * @return list<array{value:string, title:string, type:string, missing:bool}>
	 */
	public function activityOptions(?TemplateActivityCatalog $catalog, ?JournalSample $sample): array
	{
		$options = [];

		foreach ($catalog?->types() ?? [] as $type)
		{
			$options[] = $this->option('type:' . $type, $type, $type, false);
		}

		foreach ($catalog?->all() ?? [] as $activity)
		{
			$options[] = $this->option('name:' . $activity->name, $activity->title, $activity->type, false);
		}

		$missing = [];
		foreach ($sample?->records ?? [] as $record)
		{
			$name = $record['actionName'];
			if ($name !== '' && !isset($missing[$name]) && !$catalog?->find($name))
			{
				$missing[$name] = $record['actionTitle'] !== '' ? $record['actionTitle'] : $name;
			}
		}
		ksort($missing, SORT_NATURAL | SORT_FLAG_CASE);

		foreach ($missing as $name => $title)
		{
			$options[] = $this->option('name:' . $name, $title, '', true);
		}

		return $options;
	}

	/**
	 * @return list<array{code:string, params:array}>
	 */
	public function warnings(JournalFilter $filter, ?JournalSample $sample): array
	{
		$warnings = [];

		// Under the restricted tracking of the portal the template is journaled only while its term lasts.
		if (
			$filter->templateId > 0
			&& $this->tracking->isRestricted()
			&& $this->tracking->getActiveTill($filter->templateId) === null
		)
		{
			$warnings[] = $this->warning(self::WARNING_TRACKING_OFF, ['templateId' => $filter->templateId]);
		}

		if ($filter->periodClamped)
		{
			$warnings[] = $this->warning(self::WARNING_PERIOD_CLAMPED, ['days' => JournalFilter::MAX_DAYS]);
		}

		$skippedTypes = $this->skippedTypes();
		foreach ($filter->types as $type)
		{
			if ($this->isSkipped($type, $skippedTypes))
			{
				$warnings[] = $this->warning(self::WARNING_TYPE_SKIPPED, ['type' => $type]);
			}
		}

		$cleanupDays = $this->cleanupDays();
		if ($filter->from->getTimestamp() < time() - $cleanupDays * self::DAY_SECONDS)
		{
			$warnings[] = $this->warning(self::WARNING_PERIOD_BEYOND_CLEANUP, ['days' => $cleanupDays]);
		}

		if ($sample?->truncated)
		{
			$warnings[] = $this->warning(self::WARNING_TRUNCATED, [
				'processCount' => $sample->processCount,
				'oldestStarted' => $sample->oldestStarted,
			]);
		}

		if ($sample && !$sample->cacheable)
		{
			$warnings[] = $this->warning(self::WARNING_NOT_CACHED, []);
		}

		return $warnings;
	}

	private function sample(?TemplateActivityCatalog $catalog, JournalFilter $filter): JournalSample
	{
		$sample = $this->reader->read($filter, $this->resolveActionNames($catalog, $filter->activity));

		return $this->cache->put($filter, $sample) ? $sample : $sample->withoutCache();
	}

	private function readCatalog(mixed $storedTree): ?TemplateActivityCatalog
	{
		try
		{
			$tree = WorkflowTemplateTable::getFromSerializedForm($storedTree);
		}
		catch (\Throwable)
		{
			return null;
		}

		// an unreadable description is unserialized into an empty array, a readable one always has a root
		if (!is_array($tree) || empty($tree))
		{
			return null;
		}

		return TemplateActivityCatalog::fromTree($tree);
	}

	/**
	 * The same setting and default {@see \CBPTrackingService} journals by.
	 *
	 * @return int[]
	 */
	private function skippedTypes(): array
	{
		$value = (string)Option::get(
			self::MODULE_ID,
			'log_skip_types',
			\CBPTrackingType::ExecuteActivity . ',' . \CBPTrackingType::CloseActivity,
		);

		return $value === '' ? [] : array_map('intval', explode(',', $value));
	}

	/**
	 * A skip record follows the rule of the execution it stands in for, as in {@see \CBPTrackingService::canWrite()}.
	 *
	 * @param int[] $skippedTypes
	 */
	private function isSkipped(int $type, array $skippedTypes): bool
	{
		if (in_array($type, $skippedTypes, true))
		{
			return true;
		}

		return $type === \CBPTrackingType::SkipActivity
			&& in_array(\CBPTrackingType::ExecuteActivity, $skippedTypes, true)
		;
	}

	/**
	 * The same days {@see \CBPTrackingService::clearOldAgent()} cleans the journal by: fixed in the cloud, from the
	 * setting with its fallback in the box.
	 */
	private function cleanupDays(): int
	{
		if (ModuleManager::isModuleInstalled('bitrix24'))
		{
			return self::CLOUD_CLEANUP_DAYS;
		}

		$days = (int)Option::get(self::MODULE_ID, 'log_cleanup_days', (string)self::DEFAULT_CLEANUP_DAYS);

		return $days > 0 ? $days : self::DEFAULT_CLEANUP_DAYS;
	}

	private function option(string $value, string $title, string $type, bool $missing): array
	{
		return [
			'value' => $value,
			'title' => $title,
			'type' => $type,
			'missing' => $missing,
		];
	}

	private function warning(string $code, array $params): array
	{
		return [
			'code' => $code,
			'params' => $params,
		];
	}
}
