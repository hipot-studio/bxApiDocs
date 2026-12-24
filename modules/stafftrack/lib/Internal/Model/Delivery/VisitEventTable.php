<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Model\Delivery;

use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Fields\DatetimeField;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\StringField;
use Bitrix\Main\ORM\Fields\TextField;
use Bitrix\Main\Type\DateTime;

/**
 * An event of a visit waiting to be applied in CRM: its type and JSON data. IS_SENT is N until CRM applies it,
 * ATTEMPTS counts the tries.
 *
 * No object class and no collection: the storage reads and writes flat arrays.
 *
 * DO NOT WRITE ANYTHING BELOW THIS
 *
 * <<< ORMENTITYANNOTATION
 * @method static EO_VisitEvent_Query query()
 * @method static EO_VisitEvent_Result getByPrimary($primary, array $parameters = [])
 * @method static EO_VisitEvent_Result getById($id)
 * @method static EO_VisitEvent_Result getList(array $parameters = [])
 * @method static EO_VisitEvent_Entity getEntity()
 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_VisitEvent createObject($setDefaultValues = true)
 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_VisitEvent_Collection createCollection()
 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_VisitEvent wakeUpObject($row)
 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_VisitEvent_Collection wakeUpCollection($rows)
 */
class VisitEventTable extends DataManager
{
	public static function getTableName(): string
	{
		return 'b_stafftrack_delivery_visit_event';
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
			(new StringField('TYPE'))
				->configureRequired(true)
				->configureSize(32)
			,
			(new TextField('DATA'))
				->configureRequired(true)
			,
			(new IntegerField('AUTHOR_ID'))
				->configureRequired(true)
			,
			(new DatetimeField('DATE_CREATE'))
				->configureRequired(true)
				->configureDefaultValue(static fn() => new DateTime())
			,
			(new IntegerField('ATTEMPTS'))
				->configureRequired(true)
				->configureDefaultValue(0)
			,
			(new StringField('IS_SENT'))
				->configureRequired(true)
				->configureSize(1)
				->configureDefaultValue('N')
			,
		];
	}
}
