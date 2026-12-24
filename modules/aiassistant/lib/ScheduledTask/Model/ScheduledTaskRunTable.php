<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\ScheduledTask\Model;

use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Data\Internal\DeleteByFilterTrait;
use Bitrix\Main\ORM\Fields\DatetimeField;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\StringField;
use Bitrix\Main\ORM\Fields\TextField;

final class ScheduledTaskRunTable extends DataManager
{
	use DeleteByFilterTrait;

	public static function getTableName(): string
	{
		return 'b_aiassistant_cron_task_run';
	}

	/**
	 * Rows change on every status transition and are always read fresh,
	 * so caching brings no hits and only adds cache cleanup to each update.
	 */
	public static function isCacheable(): bool
	{
		return false;
	}

	public static function getMap(): array
	{
		return [
			(new IntegerField('ID'))
				->configureSize(8)
				->configurePrimary()
				->configureAutocomplete()
			,
			(new IntegerField('TASK_ID'))
				->configureRequired()
			,
			(new IntegerField('TASK_VERSION'))
				->configureRequired()
			,
			(new DatetimeField('SCHEDULED_AT'))
				->configureRequired()
			,
			(new StringField('STATUS'))
				->configureRequired()
				->configureSize(24)
			,
			(new IntegerField('ATTEMPT'))
				->configureRequired()
				->configureDefaultValue(0)
			,
			(new DatetimeField('AVAILABLE_AT'))
				->configureNullable()
			,
			(new StringField('CONTEXT_ID'))
				->configureNullable()
				->configureSize(36)
			,
			(new IntegerField('PENDING_MESSAGE_ID'))
				->configureNullable()
				->configureSize(8)
			,
			(new TextField('CALLBACK_PAYLOAD'))
				->configureNullable()
			,
			(new StringField('ERROR_CODE'))
				->configureNullable()
				->configureSize(100)
			,
			(new StringField('ERROR_MESSAGE'))
				->configureNullable()
				->configureSize(1000)
			,
			(new DatetimeField('STARTED_AT'))
				->configureNullable()
			,
			(new DatetimeField('FINISHED_AT'))
				->configureNullable()
			,
			(new DatetimeField('CREATED_AT'))
				->configureRequired()
			,
			(new DatetimeField('UPDATED_AT'))
				->configureRequired()
			,
		];
	}
}
