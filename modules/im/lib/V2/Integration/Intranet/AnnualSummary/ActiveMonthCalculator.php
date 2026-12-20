<?php

declare(strict_types=1);

namespace Bitrix\Im\V2\Integration\Intranet\AnnualSummary;

use Bitrix\Im\Model\MessageTable;
use Bitrix\Main\ORM\Fields\ExpressionField;
use Bitrix\Main\Type\Date;

/**
 * The month of the period with the most messages sent by the user, notifications excluded,
 * and the number of all messages the user sent within the range of identifiers of the period.
 *
 * Shared by the month provider and the messages provider, so the rows of a user come from one rule.
 * Chats the user has left are counted too: the query does not join the relation table.
 */
class ActiveMonthCalculator
{
	public function __construct(
		private readonly MessageIdRangeResolver $idRangeResolver,
	)
	{
	}

	public function calculate(int $userId, Date $from, Date $to): ActiveMonth
	{
		$idRange = $this->idRangeResolver->resolve($from, $to);

		if ($idRange->idFrom === null)
		{
			return new ActiveMonth(0, 0, 0);
		}

		$dayMessages = $this->countByDay($userId, $idRange);
		$monthMessages = $this->sumByMonth(
			$dayMessages,
			$from->format('Y-m-d'),
			$to->format('Y-m-d'),
		);

		// Summed before the dates are sifted: the sent-messages metric follows the identifiers alone.
		return $this->pickMostActiveMonth($monthMessages, array_sum($dayMessages));
	}

	/**
	 * The filter repeats the one of the sent-messages metric word for word, so the plan stays the same:
	 * no index carries author and date together. The date is checked in PHP over the days instead.
	 *
	 * @return array<string, int> day as stored, Y-m-d => messages
	 */
	private function countByDay(int $userId, MessageIdRange $idRange): array
	{
		$query = MessageTable::query()
			->setSelect(['DAY', 'COUNT'])
			->registerRuntimeField('DAY', new ExpressionField('DAY', 'CAST(%s AS DATE)', ['DATE_CREATE']))
			->registerRuntimeField('COUNT', new ExpressionField('COUNT', 'COUNT(*)'))
			->where('AUTHOR_ID', $userId)
			->where('NOTIFY_TYPE', \IM_NOTIFY_MESSAGE)
			->where('ID', '>=', $idRange->idFrom)
			->setGroup(['DAY'])
		;

		if ($idRange->idTo !== null)
		{
			$query->where('ID', '<', $idRange->idTo);
		}

		$dayMessages = [];

		foreach ($query->fetchAll() as $row)
		{
			// The driver turns a DATE column into Date, which keeps the stored day and has no time zone to shift.
			$day = $row['DAY'] instanceof Date ? $row['DAY']->format('Y-m-d') : (string)$row['DAY'];
			$dayMessages[$day] = (int)$row['COUNT'];
		}

		return $dayMessages;
	}

	/**
	 * The day is compared as a string, with no shift into the time zone of the user: the month of a
	 * message is the month of its DATE_CREATE.
	 *
	 * @param array<string, int> $dayMessages
	 * @return array<string, int> month, Y-m => messages
	 */
	private function sumByMonth(array $dayMessages, string $fromDay, string $toDay): array
	{
		$monthMessages = [];

		foreach ($dayMessages as $day => $messages)
		{
			if ($day < $fromDay || $day >= $toDay)
			{
				continue;
			}

			$month = substr($day, 0, 7);
			$monthMessages[$month] = ($monthMessages[$month] ?? 0) + $messages;
		}

		return $monthMessages;
	}

	/**
	 * @param array<string, int> $monthMessages
	 */
	private function pickMostActiveMonth(array $monthMessages, int $sentMessages): ActiveMonth
	{
		// Walked from the smallest month and replaced only by a larger sum, so a tie keeps the smaller month.
		ksort($monthMessages, SORT_STRING);

		$winnerMonth = 0;
		$winnerMessages = 0;

		foreach ($monthMessages as $month => $messages)
		{
			if ($messages > $winnerMessages)
			{
				$winnerMonth = (int)substr($month, 5, 2);
				$winnerMessages = $messages;
			}
		}

		return new ActiveMonth($winnerMonth, $winnerMessages, $sentMessages);
	}
}
