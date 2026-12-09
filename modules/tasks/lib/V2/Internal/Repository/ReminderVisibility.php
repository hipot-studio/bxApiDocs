<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Repository;

use Bitrix\Main\DB\SqlExpression;
use Bitrix\Main\ORM\Fields\ExpressionField;
use Bitrix\Main\ORM\Query\Filter\ConditionTree;
use Bitrix\Main\ORM\Query\Query;
use Bitrix\Tasks\Internals\Task\Reminder\ExceptionTable;
use Bitrix\Tasks\Internals\Task\Reminder\SeriesTable;
use Bitrix\Tasks\Internals\Task\ReminderTable;

final class ReminderVisibility
{
	public static function buildOrmFilter(): ConditionTree
	{
		$overrideQuery = ExceptionTable::query()
			->setSelect([new ExpressionField('IS_PRESENT', '1')])
			->where('REMINDER_ID', new SqlExpression('%s'))
			->where('ACTION', ExceptionTable::ACTION_OVERRIDE)
		;
		$seriesQuery = SeriesTable::query()
			->setSelect([new ExpressionField('IS_PRESENT', '1')])
			->where('REMINDER_ID', new SqlExpression('%s'))
			->where(
				Query::filter()
					->logic(ConditionTree::LOGIC_OR)
					->whereNull('PAUSE_REASON')
					->whereNot('PAUSE_REASON', SeriesTable::PAUSE_REASON_COMPLETED),
			)
			->where(
				Query::filter()
					->logic(ConditionTree::LOGIC_OR)
					->whereIn(
						'PAUSE_REASON',
						[
							SeriesTable::PAUSE_REASON_NO_DEADLINE,
							SeriesTable::PAUSE_REASON_DEADLINE_BOUNDARY,
						],
					)
					->whereNotNull('NEXT_BASE_SLOT_AT')
					->whereExpr("EXISTS({$overrideQuery->getQuery()})", ['REMINDER_ID']),
			)
		;

		return Query::filter()
			->logic(ConditionTree::LOGIC_OR)
			->whereNot('TYPE', ReminderTable::TYPE_SERIES)
			->whereExpr("EXISTS({$seriesQuery->getQuery()})", ['ID'])
		;
	}

	public static function isVisible(array $row): bool
	{
		if (($row['TYPE'] ?? null) !== ReminderTable::TYPE_SERIES)
		{
			return true;
		}

		$series = $row['SERIES'] ?? null;
		if (!is_array($series) || ($series['PAUSE_REASON'] ?? null) === SeriesTable::PAUSE_REASON_COMPLETED)
		{
			return false;
		}
		if (
			in_array(
				$series['PAUSE_REASON'] ?? null,
				[SeriesTable::PAUSE_REASON_NO_DEADLINE, SeriesTable::PAUSE_REASON_DEADLINE_BOUNDARY],
				true,
			)
		)
		{
			return true;
		}
		if (($series['NEXT_BASE_SLOT_AT'] ?? null) !== null)
		{
			return true;
		}

		foreach ((array)($row['EXCEPTIONS'] ?? []) as $exception)
		{
			if (($exception['ACTION'] ?? null) === ExceptionTable::ACTION_OVERRIDE)
			{
				return true;
			}
		}

		return false;
	}

	public static function invisibleSeriesIds(array $rootIds, array $seriesRows, array $exceptionRows): array
	{
		$seriesById = [];
		foreach ($seriesRows as $series)
		{
			$seriesById[(int)$series['REMINDER_ID']] = $series;
		}
		$exceptionsById = [];
		foreach ($exceptionRows as $exception)
		{
			$exceptionsById[(int)$exception['REMINDER_ID']][] = $exception;
		}

		$invisibleIds = [];
		foreach ($rootIds as $rootId)
		{
			$rootId = (int)$rootId;
			if (!self::isVisible([
				'TYPE' => ReminderTable::TYPE_SERIES,
				'SERIES' => $seriesById[$rootId] ?? null,
				'EXCEPTIONS' => $exceptionsById[$rootId] ?? [],
			]))
			{
				$invisibleIds[] = $rootId;
			}
		}

		return $invisibleIds;
	}
}
