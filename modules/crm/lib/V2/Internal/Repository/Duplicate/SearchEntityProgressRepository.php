<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Repository\Duplicate;

use Bitrix\Crm\V2\Internal\Model\Duplicate\SearchTableFactory;
use Bitrix\Main\Application;
use Bitrix\Main\ORM\Fields\ExpressionField;
use Bitrix\Main\ORM\Fields\Relations\Reference;
use Bitrix\Main\ORM\Query\Join;

final class SearchEntityProgressRepository
{
	public const PAGE_SIZE = 200;
	private array $tablesByRun = [];

	public function getEntityIdsPage(int $runId, int $afterId, int $limit = self::PAGE_SIZE): array
	{
		$keyTable = $this->table($runId, 'key');
		$rows = $keyTable::query()->setSelect(['ENTITY_ID'])->setDistinct()
			->where('RUN_ID', $runId)->where('ENTITY_ID', '>', $afterId)
			->setOrder(['ENTITY_ID' => 'ASC'])->setLimit(max(1, min(self::PAGE_SIZE, $limit)))->fetchAll();

		return array_map('intval', array_column($rows, 'ENTITY_ID'));
	}

	/** Returns at most one aggregate row per requested entity, regardless of its value count. */
	public function getStates(int $runId, array $entityIds, string $cursor = '', string $checkpoint = ''): array
	{
		$entityIds = array_values(array_unique(array_map('intval', $entityIds)));
		if ($entityIds === [])
		{
			return [];
		}
		if (count($entityIds) > self::PAGE_SIZE)
		{
			throw new \InvalidArgumentException('Entity progress requires a bounded page');
		}
		$keyTable = $this->table($runId, 'key');
		$bucketTable = $this->table($runId, 'bucket');
		[$field, $hash] = SearchKeyRepository::parseCursor($cursor);
		$helper = Application::getConnection()->getSqlHelper();
		$field = str_replace('%', '%%', $helper->forSql($field));
		$hash = str_replace('%', '%%', $helper->forSql($hash));
		$query = $keyTable::query()
			->registerRuntimeField(new Reference('BUCKET', $bucketTable,
				Join::on('this.RUN_ID', 'ref.RUN_ID')
					->whereColumn('this.FIELD_ID', 'ref.FIELD_ID')->whereColumn('this.KEY_HASH', 'ref.KEY_HASH'),
				['join_type' => Join::TYPE_INNER],
			))
			->registerRuntimeField(new ExpressionField('HAS_INCOMPLETE',
				'MAX(CASE WHEN %s > 200 THEN 1 ELSE 0 END)', ['BUCKET.ITEM_COUNT']))
			->registerRuntimeField(new ExpressionField('HAS_LATER', $this->laterExpression($cursor),
				['FIELD_ID', 'FIELD_ID', 'KEY_HASH']))
			->registerRuntimeField(new ExpressionField('AFTER_CHECKPOINT', $this->laterExpression($checkpoint),
				['FIELD_ID', 'FIELD_ID', 'KEY_HASH']))
			->registerRuntimeField(new ExpressionField('IS_CURRENT',
				"MAX(CASE WHEN %s = '{$field}' AND %s = '{$hash}' THEN 1 ELSE 0 END)", ['FIELD_ID', 'KEY_HASH']))
			->setSelect(['ENTITY_ID', 'HAS_INCOMPLETE', 'HAS_LATER', 'AFTER_CHECKPOINT', 'IS_CURRENT'])
			->where('RUN_ID', $runId)->whereIn('ENTITY_ID', $entityIds)->where('BUCKET.ITEM_COUNT', '>=', 2)
			->setGroup(['ENTITY_ID'])
		;
		$states = [];
		foreach ($query->fetchAll() as $row)
		{
			$states[(int)$row['ENTITY_ID']] = [
				'incomplete' => (int)$row['HAS_INCOMPLETE'] === 1,
				'later' => (int)$row['HAS_LATER'] === 1,
				'afterCheckpoint' => (int)$row['AFTER_CHECKPOINT'] === 1,
				'current' => (int)$row['IS_CURRENT'] === 1,
			];
		}

		return $states;
	}

	private function laterExpression(string $cursor): string
	{
		[$field, $hash] = SearchKeyRepository::parseCursor($cursor);
		$helper = Application::getConnection()->getSqlHelper();
		$field = str_replace('%', '%%', $helper->forSql($field));
		$hash = str_replace('%', '%%', $helper->forSql($hash));

		return "MAX(CASE WHEN %s > '{$field}' OR (%s = '{$field}' AND %s > '{$hash}') THEN 1 ELSE 0 END)";
	}

	private function table(int $runId, string $family): string
	{
		if (isset($this->tablesByRun[$runId][$family]))
		{
			return $this->tablesByRun[$runId][$family];
		}

		$run = (new SearchRunRepository())->getById($runId);
		if ($run === null)
		{
			throw new \UnexpectedValueException('Duplicate search run does not exist');
		}

		return $this->tablesByRun[$runId][$family] = SearchTableFactory::forType((int)$run['ENTITY_TYPE_ID'], $family);
	}
}
