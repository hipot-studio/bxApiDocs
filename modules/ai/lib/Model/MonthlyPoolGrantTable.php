<?php

namespace Bitrix\AI\Model;

use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Fields;

class MonthlyPoolGrantTable extends DataManager
{
	public static function getTableName(): string
	{
		return 'b_ai_monthly_pool_grant';
	}

	public static function getMap(): array
	{
		return [
			(new Fields\StringField('PERIOD'))->configurePrimary()->configureSize(7),
			(new Fields\IntegerField('BASE'))->configureRequired(),
			(new Fields\IntegerField('MAX_RANK'))->configureRequired(),
			(new Fields\StringField('LICENSE_TYPE'))->configureSize(64)->configureNullable(),
			(new Fields\DatetimeField('DATE_MODIFY')),
		];
	}
}
