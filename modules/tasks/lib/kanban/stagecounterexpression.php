<?php

namespace Bitrix\Tasks\Kanban;

use Bitrix\Main\Application;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\ObjectException;
use Bitrix\Main\ORM\Fields\ExpressionField;
use Bitrix\Main\Type\DateTime;
use Bitrix\Tasks\Internals\Task\Status;

/**
 * Translates a stage condition into a counter of the tasks matching it.
 *
 * The condition source is the stage ADDITIONAL_FILTER, the very same array the task selection uses,
 * so counters and columns can not drift apart. Any key or value outside the supported set is a hard
 * error: counting a partially translated condition would silently produce a plausible wrong number.
 */
class StageCounterExpression
{
	public const ALIAS_PREFIX = 'CNT_';

	private const DEADLINE_OPERATORS = [
		'<DEADLINE' => '<',
		'<=DEADLINE' => '<=',
		'>DEADLINE' => '>',
		'>=DEADLINE' => '>=',
	];

	/**
	 * The counters ask the real STATUS while the selection asks the computed one, and the two agree
	 * on these two values only: every branch of the metastatus either keeps the status itself or
	 * requires it to be outside 4 and 5. Any other value would let the number disagree with the
	 * column contents, so the whole condition is rejected instead.
	 */
	private const SUPPORTED_STATUSES = [
		Status::SUPPOSEDLY_COMPLETED,
		Status::COMPLETED,
	];

	/**
	 * @throws ArgumentException
	 * @throws ObjectException
	 */
	public function buildCounter(int $stageId, array $additionalFilter): ExpressionField
	{
		$fields = [];

		$predicates = [];
		foreach ($additionalFilter as $key => $value)
		{
			$predicates[] = $this->buildPredicate((string)$key, $value, $fields);
		}

		if (empty($predicates))
		{
			throw new ArgumentException('empty stage filter');
		}

		$condition = implode(' AND ', $predicates);
		$countedField = $this->placeholder('ID', $fields);

		return new ExpressionField(
			self::ALIAS_PREFIX . $stageId,
			'COUNT(DISTINCT CASE WHEN ' . $condition . ' THEN ' . $countedField . ' END)',
			$fields
		);
	}

	/**
	 * @param array $fields Placeholder targets of the expression, in the order the placeholders use them.
	 *
	 * @throws ArgumentException
	 * @throws ObjectException
	 */
	private function buildPredicate(string $key, mixed $value, array &$fields): string
	{
		if (isset(self::DEADLINE_OPERATORS[$key]))
		{
			return $this->placeholder('DEADLINE', $fields)
				. ' ' . self::DEADLINE_OPERATORS[$key]
				. ' ' . $this->dbDateTime($value);
		}

		// the very emptiness the selection takes for "no deadline", see the CAST_DATE branch of TaskFilterBuilder
		if ($key === 'DEADLINE' && empty($value))
		{
			return $this->placeholder('DEADLINE', $fields) . ' IS NULL';
		}

		// real STATUS, not COMPUTE_STATUS: the computed one joins b_tasks_viewed and doubles the count time,
		// while for the supported status values both give the same set
		if ($key === 'STATUS')
		{
			return $this->placeholder('STATUS', $fields) . ' IN (' . $this->statusList($key, $value) . ')';
		}

		if ($key === '!STATUS')
		{
			return $this->placeholder('STATUS', $fields) . ' NOT IN (' . $this->statusList($key, $value) . ')';
		}

		throw new ArgumentException('unsupported stage filter key: ' . $key);
	}

	private function placeholder(string $field, array &$fields): string
	{
		$fields[] = $field;

		return '%' . count($fields) . '$s';
	}

	/**
	 * Repeats the conversion the ORM does for a DatetimeField filter value, so that a task right on
	 * a period boundary lands in the same column both for the counter and for the selection.
	 *
	 * @throws ObjectException
	 */
	private function dbDateTime(mixed $value): string
	{
		if ($value instanceof DateTime)
		{
			$dateTime = $value;
		}
		else
		{
			$dateTime = DateTime::createFromUserTime((string)$value);
		}

		return Application::getConnection()->getSqlHelper()->convertToDbDateTime($dateTime);
	}

	/**
	 * @throws ArgumentException
	 */
	private function statusList(string $key, mixed $value): string
	{
		$values = array_map('intval', (array)$value);

		if (empty($values))
		{
			throw new ArgumentException('empty value list for stage filter key: ' . $key);
		}

		$unsupported = array_diff($values, self::SUPPORTED_STATUSES);
		if (!empty($unsupported))
		{
			throw new ArgumentException(
				'unsupported status value for stage filter key ' . $key . ': ' . implode(', ', $unsupported)
			);
		}

		return implode(', ', $values);
	}
}
