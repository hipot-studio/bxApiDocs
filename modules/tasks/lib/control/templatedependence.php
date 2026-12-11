<?php

namespace Bitrix\Tasks\Control;

use Bitrix\Main\Application;
use Bitrix\Main\DB\SqlException;
use Bitrix\Main\Type\Collection;
use Bitrix\Tasks\Internals\Task\Template\TemplateDependenceTable;
use Bitrix\Tasks\Internals\Task\TemplateTable;
use Throwable;

class TemplateDependence
{
	public function __construct(
		private readonly int $templateId,
	)
	{
	}

	public function add(array $data, bool $useConsistency = true): void
	{
		if (
			!array_key_exists('DEPENDS_ON', $data)
			|| !is_array($data['DEPENDS_ON'])
		)
		{
			return;
		}

		$dependencyIds = $data['DEPENDS_ON'];
		Collection::normalizeArrayValuesByInt($dependencyIds, false);

		$this->execute(function () use ($dependencyIds): void {
			$this->saveDependencies($dependencyIds);
			$this->synchronizeLegacyField();
		}, [$this->templateId], $useConsistency);
	}

	public function set(array $data, bool $useConsistency = true): void
	{
		if (
			!array_key_exists('DEPENDS_ON', $data)
			|| !is_array($data['DEPENDS_ON'])
		)
		{
			return;
		}

		$dependencyIds = $data['DEPENDS_ON'];
		Collection::normalizeArrayValuesByInt($dependencyIds, false);

		$this->execute(function () use ($dependencyIds): void {
			$this->deleteByTemplateId();
			$this->saveDependencies($dependencyIds);
			$this->synchronizeLegacyField();
		}, [$this->templateId], $useConsistency);
	}

	public function addDependencies(array $dependencyIds, bool $useConsistency): void
	{
		Collection::normalizeArrayValuesByInt($dependencyIds, false);
		if (empty($dependencyIds))
		{
			return;
		}

		$this->execute(function () use ($dependencyIds): void {
			$this->saveDependencies($dependencyIds);
			$this->synchronizeLegacyField();
		}, [$this->templateId], $useConsistency);
	}

	public function deleteDependencies(array $dependencyIds, bool $useConsistency): void
	{
		Collection::normalizeArrayValuesByInt($dependencyIds, false);
		if (empty($dependencyIds))
		{
			return;
		}

		$this->execute(function () use ($dependencyIds): void {
			TemplateDependenceTable::deleteByFilter([
				'TEMPLATE_ID' => $this->templateId,
				'DEPENDS_ON_ID' => $dependencyIds,
			]);
			$this->synchronizeLegacyField();
		}, [$this->templateId], $useConsistency);
	}

	public static function deleteByDependencyId(int $dependencyId, bool $useConsistency = true): void
	{
		if ($dependencyId <= 0)
		{
			return;
		}

		self::execute(function () use ($dependencyId): void {
			$templateIds = array_column(
				TemplateDependenceTable::query()
					->setSelect(['TEMPLATE_ID'])
					->where('DEPENDS_ON_ID', $dependencyId)
					->fetchAll(),
				'TEMPLATE_ID',
			);
			Collection::normalizeArrayValuesByInt($templateIds, false);
			self::lockTemplates($templateIds);

			TemplateDependenceTable::deleteList(['=DEPENDS_ON_ID' => $dependencyId]);
			self::synchronizeLegacyFields($templateIds);
		}, [], $useConsistency);
	}

	public function synchronizeLegacyField(): void
	{
		self::synchronizeLegacyFields([$this->templateId]);
	}

	public static function synchronizeLegacyFields(array $templateIds): void
	{
		Collection::normalizeArrayValuesByInt($templateIds, false);
		if (empty($templateIds))
		{
			return;
		}
		sort($templateIds, SORT_NUMERIC);

		$dependenciesByTemplateId = array_fill_keys($templateIds, []);
		$rows = TemplateDependenceTable::query()
			->setSelect(['TEMPLATE_ID', 'DEPENDS_ON_ID'])
			->whereIn('TEMPLATE_ID', $templateIds)
			->setOrder(['TEMPLATE_ID' => 'ASC', 'DEPENDS_ON_ID' => 'ASC'])
			->fetchAll()
		;
		foreach ($rows as $row)
		{
			$templateId = (int)$row['TEMPLATE_ID'];
			$dependencyId = (int)$row['DEPENDS_ON_ID'];
			if ($templateId > 0 && $dependencyId > 0)
			{
				$dependenciesByTemplateId[$templateId][] = $dependencyId;
			}
		}

		$connection = Application::getConnection();
		$sqlHelper = $connection->getSqlHelper();
		foreach (array_chunk($dependenciesByTemplateId, 100, true) as $chunk)
		{
			$cases = [];
			foreach ($chunk as $templateId => $dependencyIds)
			{
				$value = empty($dependencyIds)
					? 'NULL'
					: "'" . $sqlHelper->forSql(serialize($dependencyIds)) . "'";
				$cases[] = sprintf('WHEN %d THEN %s', $templateId, $value);
			}

			$connection->queryExecute(sprintf(
				'UPDATE %s SET DEPENDS_ON = CASE ID %s END WHERE ID IN (%s)',
				TemplateTable::getTableName(),
				implode(' ', $cases),
				implode(',', array_keys($chunk)),
			));
		}
	}

	private function saveDependencies(array $dependencyIds): void
	{
		Collection::normalizeArrayValuesByInt($dependencyIds, false);
		if (empty($dependencyIds))
		{
			return;
		}

		$templateDependencies = [];
		foreach ($dependencyIds as $dependencyId)
		{
			$templateDependencies[] = [
				'TEMPLATE_ID' => $this->templateId,
				'DEPENDS_ON_ID' => $dependencyId,
			];
		}

		$result = TemplateDependenceTable::addInsertIgnoreMulti($templateDependencies, true);
		if (!$result->isSuccess())
		{
			throw new SqlException($result->getError()?->getMessage() ?? 'Failed to save template dependencies');
		}
	}

	private function deleteByTemplateId(): void
	{
		TemplateDependenceTable::deleteList([
			'TEMPLATE_ID' => $this->templateId,
		]);
	}

	private static function lockTemplates(array $templateIds): void
	{
		Collection::normalizeArrayValuesByInt($templateIds, false);
		if (empty($templateIds))
		{
			return;
		}
		sort($templateIds, SORT_NUMERIC);

		$connection = Application::getConnection();
		$sqlHelper = $connection->getSqlHelper();
		$tableName = $sqlHelper->quote(TemplateTable::getTableName());
		$idField = $sqlHelper->quote('ID');
		foreach (array_chunk($templateIds, 100) as $chunk)
		{
			$connection->queryExecute(sprintf(
				'UPDATE %s SET %s = %s WHERE %s IN (%s)',
				$tableName,
				$idField,
				$idField,
				$idField,
				implode(',', $chunk),
			));
		}
	}

	private static function runInTransaction(
		callable $callback,
		array $templateIds = [],
	): void
	{
		$connection = Application::getConnection();
		$connection->startTransaction();

		try
		{
			self::lockTemplates($templateIds);
			$callback();
			$connection->commitTransaction();
		}
		catch (Throwable $throwable)
		{
			$connection->rollbackTransaction();
			throw $throwable;
		}
	}

	private static function execute(
		callable $callback,
		array $templateIds,
		bool $useConsistency,
	): void
	{
		if ($useConsistency)
		{
			self::runInTransaction($callback, $templateIds);

			return;
		}

		self::lockTemplates($templateIds);
		$callback();
	}
}
