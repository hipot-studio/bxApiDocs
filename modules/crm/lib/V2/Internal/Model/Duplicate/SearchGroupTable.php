<?php

namespace Bitrix\Crm\V2\Internal\Model\Duplicate;

use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Data\AddStrategy\Contract\AddStrategy;
use Bitrix\Main\ORM\Data\AddStrategy\InsertIgnore;
use Bitrix\Main\ORM\Data\AddStrategy\Trait\AddInsertIgnoreTrait;
use Bitrix\Main\ORM\Data\Internal\DeleteByFilterTrait;
use Bitrix\Main\ORM\Fields\BooleanField;
use Bitrix\Main\ORM\Fields\IntegerField;

class SearchGroupTable extends DataManager
{
	use DeleteByFilterTrait;
	use AddInsertIgnoreTrait;

	public static function getTableName(): string
	{
		return 'b_crm_dup_search_group_v2';
	}

	public static function getMap(): array
	{
		return [
			(new IntegerField('RUN_ID'))->configurePrimary()->configureRequired(),
			(new IntegerField('ID'))->configurePrimary()->configureRequired(),
			(new BooleanField('IS_STALE'))->configureRequired()->configureDefaultValue(false),
			(new IntegerField('ITEM_COUNT'))->configureRequired()->configureDefaultValue(0),
		];
	}

	protected static function getInsertIgnoreStrategy(): AddStrategy
	{
		return new InsertIgnore(static::getEntity(), ['RUN_ID', 'ID']);
	}
}
