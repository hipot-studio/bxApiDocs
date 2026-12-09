<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Service\AnnualSummary\Cowork;

use Bitrix\Vibecodeconnector\Internal\Entity\AnnualSummary\CoworkYearSummary;

final class CoworkSummaryResponseParser
{
	public const USER_ROWS_MAX = 100_000;

	private const COUNTER_FIELDS = ['activeDays', 'activeMinutes', 'aiRequests'];

	public function parse(array $data, int $year): CoworkYearSummary
	{
		if (!isset($data['year']) || $data['year'] !== $year)
		{
			throw new \UnexpectedValueException('Cowork summary year is missing or differs from requested');
		}

		if (!isset($data['users']) || !is_array($data['users']) || !array_is_list($data['users']))
		{
			throw new \UnexpectedValueException('Cowork summary users list is missing');
		}

		if (count($data['users']) > self::USER_ROWS_MAX)
		{
			throw new \UnexpectedValueException('Cowork summary has too many user rows');
		}

		$users = [];
		foreach ($data['users'] as $row)
		{
			$userId = $this->parseUserId($row);
			if (isset($users[$userId]))
			{
				throw new \UnexpectedValueException('Cowork summary has duplicate user rows');
			}

			$users[$userId] = $this->parseCounters($row);
		}

		$loaded = isset($data['loadedThrough']);

		return new CoworkYearSummary($year, $loaded, $users);
	}

	private function parseUserId(mixed $row): int
	{
		if (!is_array($row) || !isset($row['userId']) || !is_int($row['userId']) || $row['userId'] < 1)
		{
			throw new \UnexpectedValueException('Cowork summary row has invalid user id');
		}

		return $row['userId'];
	}

	private function parseCounters(array $row): array
	{
		$counters = [];
		foreach (self::COUNTER_FIELDS as $field)
		{
			$value = $row[$field] ?? null;
			if (!is_int($value) || $value < 0)
			{
				throw new \UnexpectedValueException('Cowork summary row has invalid counter');
			}

			$counters[$field] = $value;
		}

		return $counters;
	}
}
