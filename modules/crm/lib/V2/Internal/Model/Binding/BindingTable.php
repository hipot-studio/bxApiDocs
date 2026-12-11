<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Model\Binding;

use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Fields;

final class BindingTable extends DataManager
{
	public static function getTableName(): string
	{
		return 'b_crm_binding';
	}

	public static function getMap(): array
	{
		return [
			(new Fields\IntegerField('ID'))->configurePrimary()->configureAutocomplete(),
			(new Fields\StringField('TITLE'))->configureRequired()->configureSize(255),
			(new Fields\DatetimeField('CREATED_AT'))->configureRequired(),
			(new Fields\DatetimeField('UPDATED_AT'))->configureRequired(),
		];
	}
}
