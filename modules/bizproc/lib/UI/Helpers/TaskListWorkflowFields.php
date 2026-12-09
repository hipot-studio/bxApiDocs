<?php

namespace Bitrix\Bizproc\UI\Helpers;

use Bitrix\Bizproc\Workflow\Entity\WorkflowStateTable;
use Bitrix\Main\Type\DateTime;

/**
 * Workflow state columns of the task list are read for the tasks of the page only: joined to
 * CBPTaskService::GetList() they make MySQL read the state table for the whole task set of the user
 * before the page limit applies.
 */
final class TaskListWorkflowFields
{
	private const DEFERRABLE = [
		'WORKFLOW_STATE' => 'STATE_TITLE',
		'WORKFLOW_STARTED' => 'STARTED',
		'WORKFLOW_STARTED_BY' => 'STARTED_BY',
		'WORKFLOW_TEMPLATE_NAME' => 'TEMPLATE_NAME',
	];

	private const STATE_CHUNK = 500;

	private const STATE_JOINED = [
		'WORKFLOW_STATE',
		'WORKFLOW_STARTED',
		'WORKFLOW_STARTED_BY',
		'WORKFLOW_TEMPLATE_NAME',
		'WORKFLOW_TEMPLATE_ID',
		'WORKFLOW_TEMPLATE_TEMPLATE_ID',
		'MODULE_ID',
		'ENTITY',
		'DOCUMENT_ID',
	];

	/**
	 * Returns the state columns of $select that can be read after the page query.
	 * Nothing is deferred when the order or the filter joins the state table anyway.
	 */
	public static function getDeferred(array $select, array $order, array $filter): array
	{
		$used = array_map(static fn($key) => mb_strtoupper((string)$key), array_keys($order));
		foreach (array_keys($filter) as $key)
		{
			$used[] = ltrim(mb_strtoupper((string)$key), '!<>=%~@');
		}

		if (array_intersect($used, self::STATE_JOINED))
		{
			return [];
		}

		return array_values(array_intersect($select, array_keys(self::DEFERRABLE)));
	}

	/**
	 * Adds $fields to rows read by CDBResult::GetNext(), escaped the same way, with ~ keys.
	 * A task whose workflow state or template is missing gets null values.
	 */
	public static function fill(array $rows, array $fields): array
	{
		$fields = array_values(array_intersect($fields, array_keys(self::DEFERRABLE)));
		$workflowIds = array_unique(array_filter(array_column($rows, '~WORKFLOW_ID')));
		if (!$fields || !$workflowIds)
		{
			return $rows;
		}

		$states = self::loadStates($workflowIds, $fields);
		foreach ($rows as &$row)
		{
			$state = $states[$row['~WORKFLOW_ID'] ?? ''] ?? [];
			foreach ($fields as $field)
			{
				$value = self::stringify($state[self::DEFERRABLE[$field]] ?? null);
				$row[$field] = self::escape($value);
				$row['~' . $field] = $value;
			}
		}
		unset($row);

		return $rows;
	}

	private static function loadStates(array $workflowIds, array $fields): array
	{
		$select = ['ID'];
		foreach ($fields as $field)
		{
			$column = self::DEFERRABLE[$field];
			if ($column === 'TEMPLATE_NAME')
			{
				$select['TEMPLATE_NAME'] = 'TEMPLATE.NAME';
			}
			else
			{
				$select[] = $column;
			}
		}

		$states = [];
		foreach (array_chunk(array_values($workflowIds), self::STATE_CHUNK) as $chunk)
		{
			$iterator = WorkflowStateTable::getList([
				'select' => $select,
				'filter' => ['@ID' => $chunk],
			]);
			while ($state = $iterator->fetch())
			{
				$states[$state['ID']] = $state;
			}
		}

		return $states;
	}

	private static function stringify(mixed $value): ?string
	{
		if ($value instanceof DateTime)
		{
			// The joined query shifted the date by the offset of the current moment, not of the date itself.
			$date = (clone $value)->setDefaultTimeZone()->disableUserTime();
			$offset = \CTimeZone::GetOffset();
			if ($offset !== 0)
			{
				$date->add(($offset < 0 ? '-' : '') . 'PT' . abs($offset) . 'S');
			}

			return $date->toString();
		}

		return $value === null ? null : (string)$value;
	}

	private static function escape(?string $value): ?string
	{
		if ($value !== null && $value !== '' && preg_match('/[;&<>"]/', $value))
		{
			return htmlspecialcharsEx($value);
		}

		return $value;
	}
}
