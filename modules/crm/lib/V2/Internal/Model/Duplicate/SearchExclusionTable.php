<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Model\Duplicate;

use Bitrix\Main\ORM\Data\AddStrategy\Contract\AddStrategy;
use Bitrix\Main\ORM\Data\AddStrategy\InsertIgnore;
use Bitrix\Main\ORM\Data\AddStrategy\Trait\AddInsertIgnoreTrait;
use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Data\Internal\DeleteByFilterTrait;
use Bitrix\Main\ORM\Fields\DatetimeField;
use Bitrix\Main\ORM\Fields\IntegerField;

class SearchExclusionTable extends DataManager
{
	use DeleteByFilterTrait;
	use AddInsertIgnoreTrait;

	public static function getTableName(): string
	{
		return 'b_crm_dup_search_exclusion';
	}

	public static function getMap(): array
	{
		return [
			(new IntegerField('ID'))->configurePrimary()->configureAutocomplete(),
			(new IntegerField('USER_ID'))->configureRequired(),
			(new IntegerField('ENTITY_TYPE_ID'))->configureRequired(),
			(new IntegerField('ENTITY_ID'))->configureRequired(),
			(new DatetimeField('CREATED_AT'))->configureRequired(),
		];
	}

	protected static function getInsertIgnoreStrategy(): AddStrategy
	{
		return new InsertIgnore(static::getEntity(), ['ENTITY_TYPE_ID', 'ENTITY_ID']);
	}
}
