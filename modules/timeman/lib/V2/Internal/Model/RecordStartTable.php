<?php

declare(strict_types=1);

namespace Bitrix\Timeman\V2\Internal\Model;

use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Data\Internal\DeleteByFilterTrait;
use Bitrix\Main\ORM\Fields\DatetimeField;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\StringField;
use Bitrix\Main\ORM\Fields\Validators\LengthValidator;
use Bitrix\Main\Type\DateTime;

/**
 * Start data of a work day record, one row per record of b_timeman_entries: whether the day was started
 * by the auto start, the period it was started for, and the status of the place of the start.
 */
class RecordStartTable extends DataManager
{
	use DeleteByFilterTrait;

	public static function getTableName(): string
	{
		return 'b_timeman_entries_start';
	}

	public static function getMap(): array
	{
		return [
			(new IntegerField('ID'))
				->configurePrimary()
				->configureAutocomplete(),
			(new IntegerField('RECORD_ID'))
				->configureRequired(),
			(new IntegerField('USER_ID'))
				->configureRequired(),
			(new StringField('IS_AUTO_START'))
				->configureRequired()
				->configureDefaultValue('N')
				->addValidator(new LengthValidator(null, 1)),
			(new StringField('PERIOD_KEY'))
				->configureNullable()
				->addValidator(new LengthValidator(null, 32)),
			(new StringField('LOCATION_STATUS'))
				->configureNullable()
				->addValidator(new LengthValidator(null, 16)),
			(new DatetimeField('CREATED_AT'))
				->configureRequired()
				->configureDefaultValue(static fn (): DateTime => new DateTime()),
		];
	}
}
