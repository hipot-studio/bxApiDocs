<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Model\Duplicate;

use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Data\Internal\DeleteByFilterTrait;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\StringField;
use Bitrix\Main\ORM\Fields\Validators\LengthValidator;

class SearchKeyTable extends DataManager
{
	use DeleteByFilterTrait;

	public static function getTableName(): string
	{
		return 'b_crm_dup_search_key';
	}

	public static function getMap(): array
	{
		return [
			(new IntegerField('ID'))->configurePrimary()->configureAutocomplete(),
			(new IntegerField('RUN_ID'))->configureRequired(),
			(new StringField('FIELD_ID'))->configureRequired()->configureSize(100),
			(new StringField('KEY_HASH'))->configureRequired()->configureSize(32),
			(new StringField('VALUE_HASH'))->configureRequired()->configureSize(32),
			(new IntegerField('ENTITY_ID'))->configureRequired(),
			(new StringField('ORIGINAL_VALUE'))->configureRequired()->configureSize(1000)
				->addValidator(new LengthValidator(null, 1000)),
			(new StringField('NORMALIZED_VALUE'))->configureRequired()->configureSize(1000)
				->addValidator(new LengthValidator(null, 1000)),
		];
	}
}
