<?php

declare(strict_types=1);

namespace Bitrix\Tasks\Internals\Task\Reminder;

use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Data\Internal\DeleteByFilterTrait;
use Bitrix\Main\ORM\Fields\DatetimeField;
use Bitrix\Main\ORM\Fields\EnumField;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Tasks\Internals\Task\ReminderTable;

final class ExceptionTable extends DataManager
{
	use DeleteByFilterTrait;

	public const ACTION_SKIP = 'S';
	public const ACTION_OVERRIDE = 'O';
	public const ACTION_EARLY_DELIVERED = 'E';

	public static function getTableName(): string
	{
		return 'b_tasks_reminder_exception';
	}

	public static function getMap(): array
	{
		return [
			(new IntegerField('ID'))
				->configurePrimary()
				->configureAutocomplete(),
			(new IntegerField('REMINDER_ID'))->configureRequired(),
			(new DatetimeField('ORIGINAL_SLOT_AT'))->configureRequired(),
			(new DatetimeField('EFFECTIVE_AT'))->configureRequired(),
			(new EnumField('ACTION'))
				->configureRequired()
				->configureValues([
					self::ACTION_SKIP,
					self::ACTION_OVERRIDE,
					self::ACTION_EARLY_DELIVERED,
				]),
			(new EnumField('TRANSPORT'))
				->configureNullable()
				->configureValues([
					ReminderTable::TRANSPORT_JABBER,
					ReminderTable::TRANSPORT_EMAIL,
				]),
		];
	}
}
