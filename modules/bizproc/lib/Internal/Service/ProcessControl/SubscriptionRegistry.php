<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\ProcessControl;

use Bitrix\Bizproc\Public\Activity\Trigger\ContextFields\ProcessControlTrigger;
use Bitrix\Bizproc\Public\Entity\ProcessControl\ProcessControlEventKind;
use Bitrix\Bizproc\Public\Entity\ProcessControl\ProcessControlSubscription;
use Bitrix\Bizproc\Workflow\Template\Entity\WorkflowTemplateTriggerTable;
use Bitrix\Main\Application;
use Bitrix\Main\ORM\Fields\ExpressionField;
use Bitrix\Main\Web\Json;

/**
 * Who listens to what: the published process control nodes, read from the registry of triggers and kept in the
 * managed cache, so that an event of a template nobody watches costs no query.
 *
 * The cache holds plain arrays by the type of the node: every subscribed node once (rows) and the indexes to it
 * by the watched template (byTemplate) and for «любой шаблон» (any). The scope «этот шаблон» is put under the
 * handler template itself. A row keeps the properties of the node for the prefilter of the event; a row cached
 * before they were kept has none, and its subscription knows no properties.
 */
class SubscriptionRegistry
{
	public const CACHE_ID = 'bizproc_process_control_subscriptions';
	public const CACHE_TABLE = 'b_bp_workflow_template_trigger';
	public const CACHE_TTL = 86400;
	/**
	 * How long, in seconds, the copy of the registry kept in the memory of the process is trusted. A long-living
	 * process (the worker of the queue) learns this way of a node published by another hit: the invalidation
	 * there reaches neither the memo nor the managed cache in the memory of this process.
	 */
	public const MEMO_TTL = 30;

	private const RAW_RULES = 'RAW_APPLY_RULES';

	/** Bumped by every invalidation: an instance re-reads the cache once its memo is older. */
	private static int $version = 0;

	private ?array $registry = null;
	private int $registryVersion = -1;
	private int $registryReadAt = 0;

	/**
	 * @param array<string, ProcessControlEventKind>|null $triggers the catalog, by default the one of the module
	 */
	public function __construct(private readonly ?array $triggers = null)
	{
	}

	/**
	 * The subscriptions of the kind that watch the source template, «любой шаблон» included.
	 *
	 * @return list<ProcessControlSubscription>
	 */
	public function getSubscriptions(ProcessControlEventKind $kind, int $sourceTemplateId): array
	{
		$subscriptions = [];
		foreach ($this->getTypes($kind) as $type)
		{
			$byType = $this->getRegistry()[$type] ?? null;
			if ($byType === null)
			{
				continue;
			}

			$indexes = [...($byType['byTemplate'][$sourceTemplateId] ?? []), ...$byType['any']];
			foreach (array_unique($indexes) as $index)
			{
				$subscriptions[] = $this->makeSubscription($type, $kind, $byType['rows'][$index]);
			}
		}

		return $subscriptions;
	}

	/**
	 * Every subscription of the kind, each once.
	 *
	 * @return list<ProcessControlSubscription>
	 */
	public function getAll(ProcessControlEventKind $kind): array
	{
		$subscriptions = [];
		foreach ($this->getTypes($kind) as $type)
		{
			foreach ($this->getRegistry()[$type]['rows'] ?? [] as $row)
			{
				$subscriptions[] = $this->makeSubscription($type, $kind, $row);
			}
		}

		return $subscriptions;
	}

	/**
	 * @return list<int>|null the watched templates; null - some node watches any template, [] - nobody listens
	 */
	public function getSubscribedSourceTemplateIds(ProcessControlEventKind $kind): ?array
	{
		$sourceTemplateIds = [];
		foreach ($this->getTypes($kind) as $type)
		{
			$byType = $this->getRegistry()[$type] ?? null;
			if ($byType === null)
			{
				continue;
			}

			if ($byType['any'] !== [])
			{
				return null;
			}

			foreach (array_keys($byType['byTemplate']) as $sourceTemplateId)
			{
				$sourceTemplateIds[(int)$sourceTemplateId] = (int)$sourceTemplateId;
			}
		}

		return array_values($sourceTemplateIds);
	}

	/**
	 * The count of the invalidations made by this process: a write during which it moved has dropped the cache,
	 * that is, it concerned a process control node ({@see self::invalidateForTriggerTypes()}).
	 */
	public static function getVersion(): int
	{
		return self::$version;
	}

	/**
	 * Drops the cache of the registry for every hit, this one included.
	 */
	public static function invalidate(): void
	{
		self::$version++;
		Application::getInstance()->getManagedCache()->clean(self::CACHE_ID, self::CACHE_TABLE);
	}

	/**
	 * Drops the cache when the written rows of the registry of triggers concern a process control node, once now
	 * and once more after the hit: the write may belong to a transaction a parallel hit reads around.
	 *
	 * @param list<string> $triggerTypes the types of the nodes before and after the write
	 */
	public function invalidateForTriggerTypes(array $triggerTypes): void
	{
		if (array_intersect($triggerTypes, array_keys($this->getCatalog())) === [])
		{
			return;
		}

		self::invalidate();
		Application::getInstance()->addBackgroundJob([self::class, 'invalidate']);
	}

	/**
	 * @return array<string, ProcessControlEventKind>
	 */
	private function getCatalog(): array
	{
		return $this->triggers ?? ProcessControlTriggerCatalog::TRIGGERS;
	}

	/**
	 * @return list<string>
	 */
	private function getTypes(ProcessControlEventKind $kind): array
	{
		return array_keys(array_filter(
			$this->getCatalog(),
			static fn(ProcessControlEventKind $triggerKind): bool => $triggerKind === $kind,
		));
	}

	private function getRegistry(): array
	{
		$now = $this->now();
		$isStale = $this->registry !== null && $now - $this->registryReadAt >= self::MEMO_TTL;
		if ($this->registry !== null && $this->registryVersion === self::$version && !$isStale)
		{
			return $this->registry;
		}

		$this->registryVersion = self::$version;
		$this->registryReadAt = $now;
		$types = array_keys($this->getCatalog());
		if ($types === [])
		{
			return $this->registry = [];
		}

		$cache = Application::getInstance()->getManagedCache();
		$cacheId = self::CACHE_ID;
		if ($isStale)
		{
			// the managed cache keeps a read entry in the memory of the process too: a stale copy reads the storage
			$cached = $cache->getImmediate(self::CACHE_TTL, $cacheId, self::CACHE_TABLE);
			if (!is_array($cached))
			{
				// the read is registered before the query: a write racing an invalidation is refused by its flag
				$cache->read(self::CACHE_TTL, $cacheId, self::CACHE_TABLE);
			}
		}
		else
		{
			$cached = $cache->read(self::CACHE_TTL, $cacheId, self::CACHE_TABLE) ? $cache->get($cacheId) : false;
		}

		if (is_array($cached))
		{
			return $this->registry = $cached;
		}

		$this->registry = $this->load($types);
		$cache->setImmediate($cacheId, $this->registry);

		return $this->registry;
	}

	/**
	 * The current time in seconds; the tests move it.
	 */
	protected function now(): int
	{
		return time();
	}

	/**
	 * Reads the registry from the storage; the tests interleave an invalidation with it.
	 *
	 * @param list<string> $types
	 */
	protected function load(array $types): array
	{
		$rows
			= WorkflowTemplateTriggerTable::query()
				->registerRuntimeField(new ExpressionField(self::RAW_RULES, '%s', 'APPLY_RULES'))
				->setSelect(['TEMPLATE_ID', 'TRIGGER_NAME', 'TRIGGER_TYPE', self::RAW_RULES])
				->whereIn('TRIGGER_TYPE', $types)
				->exec()
		;

		$registry = [];
		while ($row = $rows->fetch())
		{
			$type = (string)$row['TRIGGER_TYPE'];
			$handlerTemplateId = (int)$row['TEMPLATE_ID'];
			$properties = self::decodeProperties((string)$row[self::RAW_RULES]);
			[$isAnyScope, $sourceTemplateIds] = self::readScope($properties, $handlerTemplateId);

			$registry[$type] ??= ['rows' => [], 'any' => [], 'byTemplate' => []];
			$index = count($registry[$type]['rows']);
			$registry[$type]['rows'][$index] = [
				'handlerTemplateId' => $handlerTemplateId,
				'triggerName' => (string)$row['TRIGGER_NAME'],
				'isAnyScope' => $isAnyScope,
				'sourceTemplateIds' => $sourceTemplateIds,
				'properties' => $properties,
			];

			if ($isAnyScope)
			{
				$registry[$type]['any'][] = $index;

				continue;
			}

			foreach ($sourceTemplateIds as $sourceTemplateId)
			{
				$registry[$type]['byTemplate'][$sourceTemplateId][] = $index;
			}
		}

		return $registry;
	}

	/**
	 * A row the registry cannot read watches nothing instead of breaking the reading of the others.
	 */
	private static function decodeProperties(string $rules): array
	{
		try
		{
			$decoded = $rules === '' ? [] : Json::decode($rules);
		}
		catch (\Throwable)
		{
			return [];
		}

		return is_array($decoded['Properties'] ?? null) ? $decoded['Properties'] : [];
	}

	/**
	 * The scope the way the node reads it at the start
	 * ({@see \Bitrix\Bizproc\Public\Activity\Trigger\ProcessControl\BaseProcessControlTrigger}).
	 *
	 * @return array{0: bool, 1: list<int>} whether any template is watched, and the watched ones otherwise
	 */
	private static function readScope(array $properties, int $handlerTemplateId): array
	{
		[$scope, $templateIds] = ProcessControlTrigger::readTemplateScope($properties);

		return match ($scope)
		{
			ProcessControlTrigger::SCOPE_ANY => [true, []],
			ProcessControlTrigger::SCOPE_LIST => [false, $templateIds],
			default => [false, [$handlerTemplateId]],
		};
	}

	private function makeSubscription(
		string $type,
		ProcessControlEventKind $kind,
		array $row,
	): ProcessControlSubscription
	{
		return new ProcessControlSubscription(
			(int)$row['handlerTemplateId'],
			$type,
			(string)$row['triggerName'],
			$kind,
			(bool)$row['isAnyScope'],
			array_map('intval', $row['sourceTemplateIds']),
			is_array($row['properties'] ?? null) ? $row['properties'] : null,
		);
	}
}
