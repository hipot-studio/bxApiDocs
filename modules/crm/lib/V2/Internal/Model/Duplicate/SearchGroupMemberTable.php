<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Model\Duplicate;

use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Data\Internal\DeleteByFilterTrait;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\TextField;

class SearchGroupMemberTable extends DataManager
{
	use DeleteByFilterTrait;

	public static function getTableName(): string
	{
		return 'b_crm_dup_search_group_member_v2';
	}

	public static function getMap(): array
	{
		return [
			(new IntegerField('RUN_ID'))->configurePrimary()->configureRequired(),
			(new IntegerField('ENTITY_ID'))->configurePrimary()->configureRequired(),
			(new IntegerField('GROUP_ID'))->configureRequired(),
			(new TextField('MATCH_VALUES'))->configureRequired(),
		];
	}
}
