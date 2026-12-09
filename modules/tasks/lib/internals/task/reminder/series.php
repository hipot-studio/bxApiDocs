<?php

declare(strict_types=1);

namespace Bitrix\Tasks\Internals\Task\Reminder;

use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Data\Internal\DeleteByFilterTrait;
use Bitrix\Main\ORM\Fields\DateField;
use Bitrix\Main\ORM\Fields\DatetimeField;
use Bitrix\Main\ORM\Fields\EnumField;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\StringField;

final class SeriesTable extends DataManager
{
	use DeleteByFilterTrait;

	public const FREQUENCY_DAILY = 'D';
	public const FREQUENCY_WEEKLY = 'W';
	public const FREQUENCY_MONTHLY = 'M';

	public const END_TASK_DEADLINE = 'D';
	public const END_DATE = 'A';
	public const END_COUNT = 'C';

	public const PAUSE_REASON_COMPLETED = 'C';
	public const PAUSE_REASON_NO_DEADLINE = 'N';
	public const PAUSE_REASON_DEADLINE_BOUNDARY = 'B';

	public static function getTableName(): string
	{
		return 'b_tasks_reminder_series';
	}

	public static function getMap(): array
	{
		return [
			(new IntegerField('REMINDER_ID'))
				->configurePrimary()
				->configureRequired(),
			(new StringField('TIME_ZONE_ID'))
				->configureRequired()
				->configureSize(64),
			(new DateField('START_LOCAL_DATE'))->configureRequired(),
			(new EnumField('FREQUENCY'))
				->configureRequired()
				->configureValues([
					self::FREQUENCY_DAILY,
					self::FREQUENCY_WEEKLY,
					self::FREQUENCY_MONTHLY,
				]),
			(new IntegerField('INTERVAL_VALUE'))->configureRequired(),
			(new IntegerField('WEEK_DAYS_MASK'))->configureDefaultValue(0),
			(new IntegerField('MONTH_DAY'))->configureNullable(),
			(new IntegerField('LOCAL_TIME_SECONDS'))->configureRequired(),
			(new EnumField('END_TYPE'))
				->configureRequired()
				->configureValues([
					self::END_TASK_DEADLINE,
					self::END_DATE,
					self::END_COUNT,
				]),
			(new DateField('END_LOCAL_DATE'))->configureNullable(),
			(new IntegerField('END_COUNT'))->configureNullable(),
			(new IntegerField('CONSUMED_COUNT'))->configureDefaultValue(0),
			(new EnumField('PAUSE_REASON'))
				->configureNullable()
				->configureValues([
					self::PAUSE_REASON_COMPLETED,
					self::PAUSE_REASON_NO_DEADLINE,
					self::PAUSE_REASON_DEADLINE_BOUNDARY,
				]),
			(new DatetimeField('NEXT_BASE_SLOT_AT'))->configureNullable(),
			(new DatetimeField('NEXT_EXECUTION_AT'))->configureNullable(),
			(new IntegerField('VERSION'))->configureDefaultValue(0),
		];
	}
}
