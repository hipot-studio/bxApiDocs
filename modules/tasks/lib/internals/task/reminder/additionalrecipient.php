<?php

declare(strict_types=1);

namespace Bitrix\Tasks\Internals\Task\Reminder;

use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Data\Internal\DeleteByFilterTrait;
use Bitrix\Main\ORM\Fields\EnumField;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Tasks\Internals\Task\ReminderTable;

final class AdditionalRecipientTable extends DataManager
{
	use DeleteByFilterTrait;

	public static function getTableName(): string
	{
		return 'b_tasks_reminder_additional_recipient';
	}

	public static function getMap(): array
	{
		return [
			(new IntegerField('REMINDER_ID'))
				->configurePrimary()
				->configureRequired(),
			(new EnumField('ROLE'))
				->configurePrimary()
				->configureRequired()
				->configureValues([
					ReminderTable::RECIPIENT_TYPE_RESPONSIBLE,
					ReminderTable::RECIPIENT_TYPE_ORIGINATOR,
					ReminderTable::RECIPIENT_TYPE_ACCOMPLICE,
					ReminderTable::RECIPIENT_TYPE_SELF,
				]),
		];
	}
}
