<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Model\Delivery;

use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Fields\DatetimeField;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\Type\DateTime;

/**
 * An issue of a run to the drivers. The stops it fixed point to it by their ISSUE_ID.
 *
 * No object class and no collection: the storage reads and writes flat arrays.
 *
 * DO NOT WRITE ANYTHING BELOW THIS
 *
 * <<< ORMENTITYANNOTATION
 * @method static EO_Issue_Query query()
 * @method static EO_Issue_Result getByPrimary($primary, array $parameters = [])
 * @method static EO_Issue_Result getById($id)
 * @method static EO_Issue_Result getList(array $parameters = [])
 * @method static EO_Issue_Entity getEntity()
 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Issue createObject($setDefaultValues = true)
 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Issue_Collection createCollection()
 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Issue wakeUpObject($row)
 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Issue_Collection wakeUpCollection($rows)
 */
class IssueTable extends DataManager
{
	public static function getTableName(): string
	{
		return 'b_stafftrack_delivery_issue';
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
			(new DatetimeField('ISSUED_AT'))
				->configureRequired(true)
				->configureDefaultValue(static fn() => new DateTime())
			,
			(new IntegerField('ISSUED_BY'))
				->configureRequired(true)
			,
		];
	}
}
