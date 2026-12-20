<?php

namespace Bitrix\Statistic;

use Bitrix\Main\ORM\Fields\DatetimeField;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\StringField;
use Bitrix\Main\ORM\Fields\TextField;
use Bitrix\Statistic\Internal\SearchEntityBase;

final class SearcherTable extends SearchEntityBase
{
	public static function getTableName(): string
	{
		return 'b_stat_searcher';
	}

	public static function getMap(): array
	{
		// char(1) Y/N columns are mapped as StringField (not BooleanField) to keep
		// stored/read values as literal 'Y'/'N' for the admin form and legacy consumers.
		return [
			(new IntegerField('ID'))
				->configurePrimary()
				->configureAutocomplete()
			,
			(new DatetimeField('DATE_CLEANUP'))
				->configureNullable()
			,
			(new IntegerField('TOTAL_HITS'))
				->configureDefaultValue(0)
			,
			(new StringField('SAVE_STATISTIC'))
				->configureSize(1)
				->configureDefaultValue('Y')
			,
			(new StringField('ACTIVE'))
				->configureSize(1)
				->configureDefaultValue('Y')
			,
			(new StringField('NAME'))
				->configureRequired()
				->configureSize(255)
			,
			(new TextField('USER_AGENT'))
				->configureNullable()
			,
			(new StringField('DIAGRAM_DEFAULT'))
				->configureSize(1)
				->configureDefaultValue('N')
			,
			(new IntegerField('HIT_KEEP_DAYS'))
				->configureNullable()
			,
			(new IntegerField('DYNAMIC_KEEP_DAYS'))
				->configureNullable()
			,
			(new IntegerField('PHRASES'))
				->configureDefaultValue(0)
			,
			(new IntegerField('PHRASES_HITS'))
				->configureDefaultValue(0)
			,
			(new StringField('CHECK_ACTIVITY'))
				->configureSize(1)
				->configureDefaultValue('Y')
			,
		];
	}
}
