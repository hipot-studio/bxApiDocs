<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\StartPoint;

use Bitrix\Bizproc\Api\Enum\Template\WorkflowTemplateType;
use Bitrix\Bizproc\Workflow\Template\Entity\WorkflowTemplateTriggerTable;
use Bitrix\Main\Application;
use Bitrix\Main\Data\ManagedCache;
use Bitrix\Main\ORM\Query\Query;
use Bitrix\Main\ORM\Query\Result;

/**
 * Reads the tuples of the registry of the triggers (MODULE_ID, ENTITY, DOCUMENT_TYPE, TRIGGER_TYPE) the start
 * points are made of. The registry holds the published version of a template only: drafts, pilot versions and
 * switched off nodes never get rows. The rights are applied by no method of the reader but readScopedTuples().
 *
 * The catalogue of the portal is one managed cache record, the same for every user: the tuples of the catalogue
 * with the IDs of their templates, or the tuples alone above the limits (CatalogRecord). The writes of the registry
 * and of the templates drop it through invalidateCatalog(): right away, so the next load of the catalogue reads
 * the registry anew, and once more at the end of the hit, after the transaction of the write has been committed -
 * a hit that read the registry in between could have stored what it held before.
 */
final class StartPointRegistryReader
{
	public const CACHE_DIR = 'bizproc_start_point_catalog';
	public const CACHE_ID = 'start_point_catalog';
	public const TTL = 86400;
	public const PAIR_LIMIT = 20000;
	public const SIZE_LIMIT = 524288;

	private const TUPLE_FIELDS = CatalogRecord::TUPLE_FIELDS;

	private static bool $isDeferredInvalidation = false;

	public function __construct(
		private readonly int $pairLimit = self::PAIR_LIMIT,
		private readonly int $sizeLimit = self::SIZE_LIMIT,
	)
	{
	}

	/**
	 * The tuples of the active templates among the given ones; an inactive or unknown template has no entry.
	 *
	 * @param list<int> $templateIds
	 * @return array<int, list<array{MODULE_ID: string, ENTITY: string, DOCUMENT_TYPE: string, TRIGGER_TYPE: string}>>
	 */
	public function readByTemplates(array $templateIds): array
	{
		$templateIds = array_values(array_unique(array_filter(
			array_map('intval', array_filter($templateIds, 'is_numeric')),
			static fn(int $id): bool => $id > 0,
		)));
		if (!$templateIds)
		{
			return [];
		}

		$rows = WorkflowTemplateTriggerTable::query()
			->setSelect(['TEMPLATE_ID', ...self::TUPLE_FIELDS])
			->whereIn('TEMPLATE_ID', $templateIds)
			->where('TEMPLATE.ACTIVE', true)
			->exec()
		;

		$tuples = [];
		while ($row = $rows->fetch())
		{
			$tuples[(int)$row['TEMPLATE_ID']][] = self::toTuple($row);
		}

		return $tuples;
	}

	/**
	 * The distinct tuples of the templates of the catalogue of the portal: the new editor, not system, active.
	 * One query, never cached.
	 *
	 * @return list<array{MODULE_ID: string, ENTITY: string, DOCUMENT_TYPE: string, TRIGGER_TYPE: string}>
	 */
	public function readCatalogTuples(): array
	{
		return $this->fetchTuples($this->catalogQuery()->setDistinct()->setSelect(self::TUPLE_FIELDS));
	}

	/**
	 * The catalogue of the portal from the cache. A cold read is one query of the pairs of the registry with
	 * the limit of the pairs, and above the limits one more for the distinct tuples of the catalogue.
	 */
	public function readCatalog(): CatalogRecord
	{
		$cache = self::getCache();
		if ($cache->read(self::TTL, self::CACHE_ID, self::CACHE_DIR))
		{
			$record = CatalogRecord::fromArray($cache->get(self::CACHE_ID));
			if ($record !== null)
			{
				return $record;
			}
		}

		$pairs = $this->catalogQuery()
			->setSelect(['TEMPLATE_ID', ...self::TUPLE_FIELDS])
			->setLimit($this->pairLimit + 1)
			->exec()
		;
		$record = CatalogRecord::fromRows(self::fetchRows($pairs), $this->pairLimit, $this->sizeLimit)
			?? CatalogRecord::overflow($this->readCatalogTuples())
		;

		// The entry read above is written unless it has been dropped since or the build outlived the flags of
		// the drops: then the next hit reads the registry again.
		$cache->setImmediate(self::CACHE_ID, $record->toArray());

		return $record;
	}

	/**
	 * The distinct tuples of the catalogue of the templates of the area. One query, never cached.
	 *
	 * @return list<array{MODULE_ID: string, ENTITY: string, DOCUMENT_TYPE: string, TRIGGER_TYPE: string}>
	 */
	public function readScopedTuples(TemplateScope $scope): array
	{
		if ($scope->isNone())
		{
			return [];
		}

		return $this->fetchTuples(
			WorkflowTemplateTriggerTable::query()
				->setDistinct()
				->setSelect(self::TUPLE_FIELDS)
				->whereIn('TEMPLATE_ID', $scope->templateIdQuery())
		);
	}

	/** Drops the cached catalogue now and once more at the end of the hit. */
	public static function invalidateCatalog(): void
	{
		self::getCache()->clean(self::CACHE_ID, self::CACHE_DIR);

		if (self::$isDeferredInvalidation)
		{
			return;
		}

		self::$isDeferredInvalidation = true;
		Application::getInstance()->addBackgroundJob(static function (): void {
			self::$isDeferredInvalidation = false;
			self::getCache()->clean(self::CACHE_ID, self::CACHE_DIR);
		});
	}

	private function catalogQuery(): Query
	{
		return WorkflowTemplateTriggerTable::query()
			->where('TEMPLATE.TYPE', WorkflowTemplateType::Nodes->value)
			->whereNull('TEMPLATE.SYSTEM_CODE')
			->where('TEMPLATE.ACTIVE', true)
		;
	}

	/**
	 * @return list<array{MODULE_ID: string, ENTITY: string, DOCUMENT_TYPE: string, TRIGGER_TYPE: string}>
	 */
	private function fetchTuples(Query $query): array
	{
		$tuples = [];
		foreach (self::fetchRows($query->exec()) as $row)
		{
			$tuples[] = self::toTuple($row);
		}

		return $tuples;
	}

	/** @return \Generator<array<string, mixed>> */
	private static function fetchRows(Result $result): \Generator
	{
		while ($row = $result->fetch())
		{
			yield $row;
		}
	}

	private static function getCache(): ManagedCache
	{
		return Application::getInstance()->getManagedCache();
	}

	/**
	 * @return array{MODULE_ID: string, ENTITY: string, DOCUMENT_TYPE: string, TRIGGER_TYPE: string}
	 */
	private static function toTuple(array $row): array
	{
		$tuple = [];
		foreach (self::TUPLE_FIELDS as $field)
		{
			$tuple[$field] = (string)($row[$field] ?? '');
		}

		return $tuple;
	}
}
