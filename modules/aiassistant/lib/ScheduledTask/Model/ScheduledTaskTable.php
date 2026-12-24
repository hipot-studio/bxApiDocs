<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\ScheduledTask\Model;

use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Data\Internal\DeleteByFilterTrait;
use Bitrix\Main\ORM\Fields\DatetimeField;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\StringField;
use Bitrix\Main\ORM\Fields\TextField;

final class ScheduledTaskTable extends DataManager
{
	use DeleteByFilterTrait;

	public static function getTableName(): string
	{
		return 'b_aiassistant_cron_task';
	}

	/**
	 * Rows are read by the dispatcher and recovery cycles and never with a cached TTL,
	 * so caching only makes every status transition clean the entity cache directory.
	 */
	public static function isCacheable(): bool
	{
		return false;
	}

	public static function getMap(): array
	{
		return [
			(new IntegerField('ID'))
				->configurePrimary()
				->configureAutocomplete()
			,
			(new IntegerField('USER_ID'))
				->configureRequired()
			,
			(new StringField('TITLE'))
				->configureRequired()
				->configureSize(255)
			,
			(new TextField('PROMPT'))
				->configureRequired()
			,
			(new StringField('SCHEDULE_TYPE'))
				->configureRequired()
				->configureSize(20)
			,
			(new TextField('SCHEDULE_DATA'))
				->configureRequired()
			,
			(new StringField('TIMEZONE'))
				->configureRequired()
				->configureSize(64)
			,
			(new DatetimeField('NEXT_EXEC_AT'))
				->configureNullable()
			,
			(new StringField('DELIVERY_MODE'))
				->configureRequired()
				->configureSize(20)
				->configureDefaultValue('new')
			,
			(new IntegerField('DELIVERY_CHAT_ID'))
				->configureNullable()
			,
			(new StringField('STATUS'))
				->configureRequired()
				->configureSize(20)
			,
			(new IntegerField('VERSION'))
				->configureRequired()
				->configureDefaultValue(1)
			,
			(new DatetimeField('CREATED_AT'))
				->configureRequired()
			,
			(new DatetimeField('UPDATED_AT'))
				->configureRequired()
			,
			(new TextField('STATE'))
				->configureNullable()
			,
			(new DatetimeField('LAST_SUCCESS_AT'))
				->configureNullable()
			,
			// Start of the run that stored LAST_SUCCESS_AT, orders overlapping runs; not exposed.
			(new DatetimeField('LAST_SUCCESS_RUN_STARTED_AT'))
				->configureNullable()
			,
		];
	}
}
