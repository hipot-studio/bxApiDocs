<?php

namespace Bitrix\Bizproc\Worker\Task;

use Bitrix\Bizproc\Workflow\Task\TaskSearchContentTable;
use Bitrix\Bizproc\Workflow\Task\TaskTable;
use Bitrix\Main;
use Bitrix\Main\DB\SqlExpression;
use Bitrix\Main\ORM\Fields\Relations\Reference;
use Bitrix\Main\ORM\Query\Join;
use Bitrix\Main\ORM\Query\Query;

class ClearSearchContentAgent
{
	protected const CLEAR_LOG_SELECT_LIMIT = 50000;
	protected const CLEAR_LOG_DELETE_LIMIT = 1000;

	public static function getName()
	{
		return static::class . '::execute();';
	}

	public static function execute()
	{
		$days = 180;
		if (!Main\ModuleManager::isModuleInstalled('bitrix24'))
		{
			$days = (int)Main\Config\Option::get('bizproc', 'search_cleanup_days', 180);
		}

		static::clear($days);

		return static::getName();
	}

	private static function clear(int $days): void
	{
		$helper = TaskSearchContentTable::getEntity()->getConnection()->getSqlHelper();

		$ids = TaskSearchContentTable::query()
			->setSelect(['TASK_ID'])
			->registerRuntimeField(
				(new Reference('CLEAR_TASK', TaskTable::class, Join::on('this.TASK_ID', 'ref.ID')))
					->configureJoinType(Join::TYPE_INNER)
			)
			// the window is computed by the database clock
			->where('CLEAR_TASK.MODIFIED', '<', new SqlExpression($helper->addDaysToDateTime(-1 * $days)))
			->where('CLEAR_TASK.MODIFIED', '>', new SqlExpression($helper->addDaysToDateTime(-1 * ($days + 1))))
			->setLimit(static::CLEAR_LOG_SELECT_LIMIT)
			->fetchAll()
		;

		if (!$ids)
		{
			return;
		}

		$ids = array_map('intval', array_column($ids, 'TASK_ID'));
		foreach (array_chunk($ids, static::CLEAR_LOG_DELETE_LIMIT) as $partIds)
		{
			TaskSearchContentTable::deleteByFilterAndCount(Query::filter()->whereIn('TASK_ID', $partIds));
		}
	}
}
