<?php

namespace Bitrix\Bizproc\Worker\Workflow;

use Bitrix\Bizproc\Workflow\Entity\WorkflowFilterTable;
use Bitrix\Main;
use Bitrix\Main\Application;
use Bitrix\Main\DB\SqlExpression;

class ClearFilterAgent
{
	protected const CLEAR_LOG_SELECT_LIMIT = 50000;
	protected const CLEAR_LOG_DELETE_LIMIT = 1000;
	private const AGENT_INTERVAL = 15 * 60;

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
		$helper = Application::getConnection()->getSqlHelper();
		$limit = static::CLEAR_LOG_SELECT_LIMIT;
		$partLimit = static::CLEAR_LOG_DELETE_LIMIT;

		$ids = WorkflowFilterTable::query()
			->setSelect(['WORKFLOW_ID'])
			->where('STARTED', '<', new SqlExpression($helper->addDaysToDateTime(-1 * $days)))
			->setLimit($limit)
			->fetchAll()
		;
		$idsCount = count($ids);

		if ($idsCount > 0)
		{
			while ($partIds = array_splice($ids, 0, $partLimit))
			{
				WorkflowFilterTable::deleteByFilter([
					'@WORKFLOW_ID' => array_column($partIds, 'WORKFLOW_ID'),
				]);
			}
		}

		global $pPERIOD;
		if ($idsCount === $limit)
		{
			$pPERIOD = self::AGENT_INTERVAL;
		}
		else
		{
			$pPERIOD = strtotime('tomorrow 01:00') - time();
		}
	}
}
