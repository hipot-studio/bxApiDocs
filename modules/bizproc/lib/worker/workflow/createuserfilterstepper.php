<?php

namespace Bitrix\Bizproc\Worker\Workflow;

use Bitrix\Bizproc\Workflow\Entity\WorkflowFilterTable;
use Bitrix\Bizproc\Workflow\Entity\WorkflowStateTable;
use Bitrix\Bizproc\Workflow\Entity\WorkflowUserTable;
use Bitrix\Main;
use Bitrix\Main\Application;
use Bitrix\Main\DB\SqlExpression;
use Bitrix\Main\Type\DateTime;

class CreateUserFilterStepper extends Main\Update\Stepper
{
	protected static $moduleId = 'bizproc';

	private const STEP_ROWS_LIMIT = 100;

	public function execute(array &$option)
	{
		$helper = Application::getConnection()->getSqlHelper();

		$userId = (int)$this->getOuterParams()[0];
		$lastTs = (int)($this->getOuterParams()[1] ?? 0);
		$limit = self::STEP_ROWS_LIMIT;

		$query = WorkflowUserTable::query()
			->setSelect(['WORKFLOW_ID', 'MODIFIED'])
			->where('USER_ID', $userId)
			->where('MODIFIED', '>', new SqlExpression($helper->addDaysToDateTime(-180)))
			->setOrder(['MODIFIED' => 'DESC'])
			->setLimit($limit)
		;
		if ($lastTs > 0)
		{
			$query->where('MODIFIED', '<=', new SqlExpression('?s', date('Y-m-d H:i:s', $lastTs)));
		}
		$queryRows = $query->fetchAll();

		$ids = array_column($queryRows, 'WORKFLOW_ID');

		if (empty($ids))
		{
			return self::FINISH_EXECUTION;
		}

		/** @var Main\Type\DateTime $lastModified */
		$lastModified = end($queryRows)['MODIFIED'];
		$newLastTs = ($lastModified?->getTimestamp()) ?? $lastTs;
		if ($newLastTs === $lastTs)
		{
			--$newLastTs;
		}

		$this->setOuterParams([$userId, $newLastTs]);

		$this->addFilters($ids);

		if (count($ids) < $limit)
		{
			return self::FINISH_EXECUTION;
		}

		return self::CONTINUE_EXECUTION;
	}

	private function addFilters(array $workflowIds): void
	{
		$states = WorkflowStateTable::query()
			->setSelect(['ID', 'MODULE_ID', 'ENTITY', 'DOCUMENT_ID', 'WORKFLOW_TEMPLATE_ID', 'STARTED'])
			->whereIn('ID', $workflowIds)
			->exec()
		;

		$filters = [];
		while ($state = $states->fetch())
		{
			$filters[] = [
				'WORKFLOW_ID' => $state['ID'],
				'MODULE_ID' => $state['MODULE_ID'] ?? '',
				'ENTITY' => $state['ENTITY'],
				'DOCUMENT_ID' => $state['DOCUMENT_ID'],
				'TEMPLATE_ID' => (int)$state['WORKFLOW_TEMPLATE_ID'],
				'STARTED' => $state['STARTED'] instanceof DateTime ? $state['STARTED'] : new DateTime(),
			];
		}

		if ($filters)
		{
			WorkflowFilterTable::addInsertIgnoreMulti($filters, true);
		}
	}

	public static function bindUser(int $userId): void
	{
		static::bind(0, [$userId]);
	}
}
