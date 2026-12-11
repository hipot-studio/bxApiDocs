<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Model\Binding;

use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Fields;

final class ObjectTable extends DataManager
{
	public static function getTableName(): string
	{
		return 'b_crm_binding_object';
	}

	public static function getMap(): array
	{
		return [
			(new Fields\IntegerField('ID'))->configurePrimary()->configureAutocomplete(),
			(new Fields\IntegerField('BINDING_ID'))->configureRequired(),
			(new Fields\IntegerField('ENTITY_TYPE_ID'))->configureRequired(),
			(new Fields\StringField('TITLE'))->configureRequired()->configureSize(255),
			(new Fields\StringField('CODE'))->configureRequired()->configureSize(64),
			(new Fields\BooleanField('IS_MULTIPLE'))
				->configureRequired()
				->configureValues('N', 'Y')
				->configureDefaultValue(false),
			(new Fields\BooleanField('IS_REQUIRED'))
				->configureRequired()
				->configureValues('N', 'Y')
				->configureDefaultValue(false),
			(new Fields\IntegerField('PARENT_ID'))->configureNullable(),
			(new Fields\IntegerField('SORT'))->configureRequired()->configureDefaultValue(0),
		];
	}
}
