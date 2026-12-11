<?php

declare(strict_types=1);

namespace Bitrix\Booking\Internals\Model;

use Bitrix\Booking\Internals\Model\Trait\InsertIgnoreTrait;
use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Data\Internal\DeleteByFilterTrait;
use Bitrix\Main\ORM\Fields\IntegerField;

/**
 * Class ResourceOrderTable
 *
 * DO NOT WRITE ANYTHING BELOW THIS
 *
 * <<< ORMENTITYANNOTATION
 * @method static EO_ResourceOrder_Query query()
 * @method static EO_ResourceOrder_Result getByPrimary($primary, array $parameters = [])
 * @method static EO_ResourceOrder_Result getById($id)
 * @method static EO_ResourceOrder_Result getList(array $parameters = [])
 * @method static EO_ResourceOrder_Entity getEntity()
 * @method static \Bitrix\Booking\Internals\Model\EO_ResourceOrder createObject($setDefaultValues = true)
 * @method static \Bitrix\Booking\Internals\Model\EO_ResourceOrder_Collection createCollection()
 * @method static \Bitrix\Booking\Internals\Model\EO_ResourceOrder wakeUpObject($row)
 * @method static \Bitrix\Booking\Internals\Model\EO_ResourceOrder_Collection wakeUpCollection($rows)
 */
final class ResourceOrderTable extends DataManager
{
	use InsertIgnoreTrait;
	use DeleteByFilterTrait;

	public static function getTableName(): string
	{
		return 'b_booking_resource_order';
	}

	public static function getMap(): array
	{
		return [
			(new IntegerField('ID'))
				->configurePrimary()
				->configureAutocomplete(),

			(new IntegerField('MANAGER_ID'))
				->configureRequired(),

			(new IntegerField('RESOURCE_ID'))
				->configureRequired(),

			(new IntegerField('SORT'))
				->configureDefaultValue(0)
				->configureRequired(),
		];
	}
}
