<?php

declare(strict_types=1);

namespace Bitrix\Vote\Model;

use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Fields\DatetimeField;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\StringField;

class AuthorResultViewTable extends DataManager
{
	public static function getTableName(): string
	{
		return 'b_vote_author_result_view';
	}

	public static function getMap(): array
	{
		return [
			(new IntegerField('VOTE_ID'))->configurePrimary(),
			(new IntegerField('AUTHOR_ID'))->configurePrimary(),
			(new StringField('KIND'))->configureRequired()->configureSize(20),
			(new DatetimeField('CREATED_AT'))->configureRequired(),
		];
	}
}
