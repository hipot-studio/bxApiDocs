<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Model\Delivery;

use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Fields\DateField;
use Bitrix\Main\ORM\Fields\DatetimeField;
use Bitrix\Main\ORM\Fields\FloatField;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\StringField;
use Bitrix\Main\Type\DateTime;

/**
 * A visit to the client of a deal: its date, window, address and client snapshot. The activity of the deal is
 * its copy in CRM, ACTIVITY_ID is NULL until the visit is tied to one. STATE is draft, active or cancelled;
 * DELIVERY_STATUS is planned, delivered or not_delivered, NULL while the visit is not marked. An active visit the
 * manager cancelled while it has a driver stays in its run with CANCELLED_BY set.
 *
 * No object class and no collection: the storage reads and writes flat arrays.
 *
 * DO NOT WRITE ANYTHING BELOW THIS
 *
 * <<< ORMENTITYANNOTATION
 * @method static EO_Visit_Query query()
 * @method static EO_Visit_Result getByPrimary($primary, array $parameters = [])
 * @method static EO_Visit_Result getById($id)
 * @method static EO_Visit_Result getList(array $parameters = [])
 * @method static EO_Visit_Entity getEntity()
 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Visit createObject($setDefaultValues = true)
 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Visit_Collection createCollection()
 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Visit wakeUpObject($row)
 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Visit_Collection wakeUpCollection($rows)
 */
class VisitTable extends DataManager
{
	public static function getTableName(): string
	{
		return 'b_stafftrack_delivery_visit';
	}

	public static function getMap(): array
	{
		return [
			(new IntegerField('ID'))
				->configurePrimary(true)
				->configureAutocomplete(true)
			,
			(new IntegerField('DEAL_ID'))
				->configureRequired(true)
			,
			(new IntegerField('ACTIVITY_ID'))
				->configureNullable()
			,
			(new StringField('STATE'))
				->configureRequired(true)
				->configureSize(16)
				->configureDefaultValue('draft')
			,
			(new StringField('IS_ACTIVITY_DELETED'))
				->configureRequired(true)
				->configureSize(1)
				->configureDefaultValue('N')
			,
			(new DateField('VISIT_DATE'))
				->configureRequired(true)
			,
			// Minutes from midnight, both ends optional.
			(new IntegerField('WINDOW_FROM'))
				->configureNullable()
			,
			(new IntegerField('WINDOW_TO'))
				->configureNullable()
			,
			(new StringField('ADDRESS'))
				->configureSize(500)
				->configureDefaultValue('')
			,
			// NULL when the address was not found on the map.
			(new FloatField('LATITUDE'))
				->configureNullable()
			,
			(new FloatField('LONGITUDE'))
				->configureNullable()
			,
			// Empty when the deal has neither a company nor a contact.
			(new StringField('CLIENT_TYPE'))
				->configureSize(16)
				->configureDefaultValue('')
			,
			(new IntegerField('CLIENT_ID'))
				->configureRequired(true)
			,
			(new StringField('COMMENT'))
				->configureSize(1000)
				->configureNullable()
			,
			(new StringField('DELIVERY_STATUS'))
				->configureSize(16)
				->configureNullable()
			,
			(new StringField('DELIVERY_REASON'))
				->configureSize(255)
				->configureNullable()
			,
			(new StringField('RESULT_SOURCE'))
				->configureSize(16)
				->configureNullable()
			,
			(new IntegerField('REVISION'))
				->configureRequired(true)
				->configureDefaultValue(0)
			,
			(new IntegerField('CREATED_BY'))
				->configureRequired(true)
			,
			(new DatetimeField('DATE_CREATE'))
				->configureRequired(true)
				->configureDefaultValue(static fn() => new DateTime())
			,
			(new IntegerField('UPDATED_BY'))
				->configureNullable()
			,
			(new DatetimeField('DATE_UPDATE'))
				->configureNullable()
			,
			// The manager who cancelled the visit that stays in a run; NULL while the visit is not cancelled.
			(new IntegerField('CANCELLED_BY'))
				->configureNullable()
			,
			// The last cancel or restore of the visit.
			(new DatetimeField('CANCELLED_AT'))
				->configureNullable()
			,
			// The user notified of the cancel.
			(new IntegerField('CANCEL_NOTICE_TO'))
				->configureNullable()
			,
		];
	}
}
