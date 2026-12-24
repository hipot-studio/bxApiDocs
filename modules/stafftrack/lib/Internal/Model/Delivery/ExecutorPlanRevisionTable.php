<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Model\Delivery;

use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Fields\DateField;
use Bitrix\Main\ORM\Fields\DatetimeField;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\StringField;

/**
 * Class ExecutorPlanRevisionTable
 *
 * DO NOT WRITE ANYTHING BELOW THIS
 *
 * <<< ORMENTITYANNOTATION
 * @method static EO_ExecutorPlanRevision_Query query()
 * @method static EO_ExecutorPlanRevision_Result getByPrimary($primary, array $parameters = [])
 * @method static EO_ExecutorPlanRevision_Result getById($id)
 * @method static EO_ExecutorPlanRevision_Result getList(array $parameters = [])
 * @method static EO_ExecutorPlanRevision_Entity getEntity()
 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorPlanRevision createObject($setDefaultValues = true)
 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorPlanRevision_Collection createCollection()
 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorPlanRevision wakeUpObject($row)
 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorPlanRevision_Collection wakeUpCollection($rows)
 */
final class ExecutorPlanRevisionTable extends DataManager
{
	public static function getTableName(): string
	{
		return 'b_stafftrack_delivery_exec_revision';
	}

	public static function getMap(): array
	{
		return [
			(new IntegerField('ID'))->configurePrimary()->configureAutocomplete(),
			(new IntegerField('ACTOR_ID'))->configureRequired(),
			(new DateField('PLAN_DATE'))->configureRequired(),
			(new IntegerField('REVISION'))->configureRequired(),
			(new StringField('DIGEST'))->configureSize(64)->configureNullable(),
			(new IntegerField('POINT_COUNT'))->configureRequired(),
			(new IntegerField('EFFECT_ID'))->configureNullable(),
			(new DatetimeField('SCANNED_AT'))->configureRequired(),
		];
	}
}
