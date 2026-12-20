<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Internal\Model;

use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\StringField;
use Bitrix\Main\ORM\Fields\TextField;

class AnnualSummaryCardTable extends DataManager
{
	public static function getTableName(): string
	{
		return 'b_intranet_annual_summary_card';
	}

	public static function getMap(): array
	{
		return [
			(new IntegerField('ID'))
				->configurePrimary()
				->configureAutocomplete(),
			(new IntegerField('USER_ID'))
				->configureRequired(),
			(new StringField('CARD_TYPE'))
				->configureSize(64)
				->configureRequired(),
			(new TextField('TITLE'))
				->configureNullable()
				->configureDefaultValue(null),
			(new TextField('STATISTIC'))
				->configureNullable()
				->configureDefaultValue(null),
			(new TextField('DESCRIPTION'))
				->configureNullable()
				->configureDefaultValue(null),
			(new TextField('THEME'))
				->configureNullable()
				->configureDefaultValue(null),
		];
	}
}
