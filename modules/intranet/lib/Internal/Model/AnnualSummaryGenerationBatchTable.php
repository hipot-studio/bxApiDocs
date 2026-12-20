<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Internal\Model;

use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\StringField;

class AnnualSummaryGenerationBatchTable extends DataManager
{
	public static function getTableName(): string
	{
		return 'b_intranet_annual_summary_generation_batch';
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
			(new StringField('STATUS'))
				->configureSize(32)
				->configureRequired(),
		];
	}
}
