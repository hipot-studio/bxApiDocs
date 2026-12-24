<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Provider\CheckInPeriod;

use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Main\Type\Date;

final class LocalPeriod
{
	public const MAX_DAYS = 31;

	public const ERROR_INVALID_DATE = 'STAFFTRACK_CHECK_IN_PERIOD_INVALID_DATE';
	public const ERROR_PERIOD_ORDER = 'STAFFTRACK_CHECK_IN_PERIOD_ORDER';
	public const ERROR_PERIOD_TOO_LONG = 'STAFFTRACK_CHECK_IN_PERIOD_TOO_LONG';

	private const FIELD_FROM = 'dateFrom';
	private const FIELD_TO = 'dateTo';
	private const DAY_FORMAT = 'Y-m-d';
	private const DAY_PATTERN = '/^(\d{4})-(\d{2})-(\d{2})$/';
	private const MIN_YEAR = 1970;
	private const MAX_YEAR = 2999;

	public function __construct(
		public readonly Date $from,
		public readonly Date $to,
	)
	{
	}

	public static function parse(?string $from, ?string $to): Result
	{
		$result = new Result();

		$fromDay = self::parseDay($from);
		if ($fromDay === null)
		{
			return $result->addError(self::error('Invalid date', self::ERROR_INVALID_DATE, self::FIELD_FROM));
		}

		$toDay = self::parseDay($to);
		if ($toDay === null)
		{
			return $result->addError(self::error('Invalid date', self::ERROR_INVALID_DATE, self::FIELD_TO));
		}

		if ($fromDay > $toDay)
		{
			return $result->addError(
				self::error('The period ends before it starts', self::ERROR_PERIOD_ORDER, self::FIELD_TO),
			);
		}

		if ($fromDay->diff($toDay)->days + 1 > self::MAX_DAYS)
		{
			return $result->addError(
				self::error(
					'The period is longer than ' . self::MAX_DAYS . ' days',
					self::ERROR_PERIOD_TOO_LONG,
					self::FIELD_TO,
				),
			);
		}

		return $result->setData([
			'period' => new self(
				new Date($fromDay->format(self::DAY_FORMAT), self::DAY_FORMAT),
				new Date($toDay->format(self::DAY_FORMAT), self::DAY_FORMAT),
			),
		]);
	}

	/**
	 * @return list<string>
	 */
	public function days(): array
	{
		$first = self::parseDay($this->from->format(self::DAY_FORMAT));
		$last = self::parseDay($this->to->format(self::DAY_FORMAT));
		if ($first === null || $last === null || $first > $last)
		{
			return [];
		}

		$days = [];
		$count = $first->diff($last)->days + 1;
		for ($offset = 0; $offset < $count; $offset++)
		{
			$days[] = $first->add(new \DateInterval('P' . $offset . 'D'))->format(self::DAY_FORMAT);
		}

		return $days;
	}

	private static function parseDay(?string $value): ?\DateTimeImmutable
	{
		if ($value === null || !preg_match(self::DAY_PATTERN, $value, $parts))
		{
			return null;
		}

		$year = (int)$parts[1];
		if ($year < self::MIN_YEAR || $year > self::MAX_YEAR || !checkdate((int)$parts[2], (int)$parts[3], $year))
		{
			return null;
		}

		$day = \DateTimeImmutable::createFromFormat('!Y-m-d', $value, new \DateTimeZone('UTC'));

		return $day === false ? null : $day;
	}

	private static function error(string $message, string $code, string $field): Error
	{
		return new Error($message, $code, ['field' => $field]);
	}
}
