<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Model\Binding;

use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Fields;

final class ConnectionTable extends DataManager
{
	public static function getTableName(): string
	{
		return 'b_crm_binding_connection';
	}

	public static function getMap(): array
	{
		return [
			(new Fields\IntegerField('ID'))->configurePrimary()->configureAutocomplete(),
			(new Fields\IntegerField('BINDING_ID'))->configureRequired(),
			(new Fields\IntegerField('ENTITY_TYPE_ID'))->configureRequired(),
		];
	}
}
