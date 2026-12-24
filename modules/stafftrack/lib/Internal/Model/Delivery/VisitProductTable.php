<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Model\Delivery;

use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Fields\FloatField;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\StringField;

/**
 * A product of a visit: a product row of the deal with the snapshot of its name, measure and quantity. One row of
 * the deal goes to several visits, but once into each.
 *
 * No object class and no collection: the storage reads and writes flat arrays.
 *
 * DO NOT WRITE ANYTHING BELOW THIS
 *
 * <<< ORMENTITYANNOTATION
 * @method static EO_VisitProduct_Query query()
 * @method static EO_VisitProduct_Result getByPrimary($primary, array $parameters = [])
 * @method static EO_VisitProduct_Result getById($id)
 * @method static EO_VisitProduct_Result getList(array $parameters = [])
 * @method static EO_VisitProduct_Entity getEntity()
 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_VisitProduct createObject($setDefaultValues = true)
 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_VisitProduct_Collection createCollection()
 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_VisitProduct wakeUpObject($row)
 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_VisitProduct_Collection wakeUpCollection($rows)
 */
class VisitProductTable extends DataManager
{
	public static function getTableName(): string
	{
		return 'b_stafftrack_delivery_visit_product';
	}

	public static function getMap(): array
	{
		return [
			(new IntegerField('ID'))
				->configurePrimary(true)
				->configureAutocomplete(true)
			,
			(new IntegerField('VISIT_ID'))
				->configureRequired(true)
			,
			(new IntegerField('PRODUCT_ROW_ID'))
				->configureRequired(true)
			,
			(new IntegerField('PRODUCT_ID'))
				->configureRequired(true)
			,
			(new StringField('PRODUCT_NAME'))
				->configureSize(255)
				->configureDefaultValue('')
			,
			(new StringField('MEASURE_NAME'))
				->configureSize(50)
				->configureNullable()
			,
			(new FloatField('QUANTITY'))
				->configureRequired(true)
			,
		];
	}
}
