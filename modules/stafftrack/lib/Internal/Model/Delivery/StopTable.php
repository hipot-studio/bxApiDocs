<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Model\Delivery;

use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Fields\DateField;
use Bitrix\Main\ORM\Fields\FloatField;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\StringField;

/**
 * A stop of a run: a deal with the snapshot of its client, address, coordinates and window taken when the
 * stop was added. DELIVERY_DATE is a copy of the date of the run, as a date is read across the runs of all
 * the authors. CRM_MARK is none, created or failed, or pending while the stop is claimed for its activity in CRM.
 *
 * No object class and no collection: the storage reads and writes flat arrays.
 *
 * DO NOT WRITE ANYTHING BELOW THIS
 *
 * <<< ORMENTITYANNOTATION
 * @method static EO_Stop_Query query()
 * @method static EO_Stop_Result getByPrimary($primary, array $parameters = [])
 * @method static EO_Stop_Result getById($id)
 * @method static EO_Stop_Result getList(array $parameters = [])
 * @method static EO_Stop_Entity getEntity()
 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Stop createObject($setDefaultValues = true)
 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Stop_Collection createCollection()
 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Stop wakeUpObject($row)
 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Stop_Collection wakeUpCollection($rows)
 */
class StopTable extends DataManager
{
	public static function getTableName(): string
	{
		return 'b_stafftrack_delivery_stop';
	}

	public static function getMap(): array
	{
		return [
			(new IntegerField('ID'))
				->configurePrimary(true)
				->configureAutocomplete(true)
			,
			(new IntegerField('RUN_ID'))
				->configureRequired(true)
			,
			(new DateField('DELIVERY_DATE'))
				->configureRequired(true)
			,
			(new IntegerField('DEAL_ID'))
				->configureRequired(true)
			,
			// Empty when the deal has neither a company nor a contact.
			(new StringField('CLIENT_TYPE'))
				->configureSize(16)
				->configureDefaultValue('')
			,
			(new IntegerField('CLIENT_ID'))
				->configureRequired(true)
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
			// Minutes from midnight, both ends optional.
			(new IntegerField('WINDOW_FROM'))
				->configureNullable()
			,
			(new IntegerField('WINDOW_TO'))
				->configureNullable()
			,
			(new IntegerField('DRIVER_ID'))
				->configureNullable()
			,
			(new StringField('REASON_CODE'))
				->configureSize(32)
				->configureNullable()
			,
			(new IntegerField('REASON_ZONE_ID'))
				->configureNullable()
			,
			(new IntegerField('IS_PINNED'))
				->configureRequired(true)
				->configureDefaultValue(0)
			,
			(new IntegerField('ISSUE_ID'))
				->configureNullable()
			,
			(new IntegerField('ACTIVITY_ID'))
				->configureNullable()
			,
			(new StringField('CRM_MARK'))
				->configureRequired(true)
				->configureSize(16)
				->configureDefaultValue('none')
			,
			(new IntegerField('VISIT_ID'))
				->configureNullable()
			,
			(new StringField('COMMENT'))
				->configureSize(1000)
				->configureNullable()
			,
			(new IntegerField('SORT'))
				->configureNullable()
			,
			(new StringField('DELIVERY_STATUS'))
				->configureSize(16)
				->configureNullable()
			,
			(new IntegerField('ISSUED_NUMBER'))
				->configureNullable()
			,
			(new StringField('SHEET_MARK'))
				->configureSize(16)
				->configureNullable()
			,
			// manual or route; a SORT without it is a manual place.
			(new StringField('SORT_SOURCE'))
				->configureSize(16)
				->configureNullable()
			,
			(new IntegerField('REASON_VALUE'))
				->configureNullable()
			,
			// The user who gave the stop its driver by hand or by a distribution; NULL without a driver.
			(new IntegerField('DRIVER_SET_BY'))
				->configureNullable()
			,
			// Minutes spent at the stop; NULL takes the value of the portal.
			(new IntegerField('SERVICE_MINUTES'))
				->configureNullable()
			,
			// Seconds from midnight, fixed when the stop is issued.
			(new IntegerField('PLAN_ARRIVAL'))
				->configureNullable()
			,
			(new IntegerField('PLAN_DEPARTURE'))
				->configureNullable()
			,
			// R: the plan counts the roads, S: the straight line.
			(new StringField('PLAN_SOURCE'))
				->configureSize(1)
				->configureNullable()
			,
		];
	}
}
