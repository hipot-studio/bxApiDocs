<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Model\Pilot;

use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Fields\DateField;
use Bitrix\Main\ORM\Fields\DatetimeField;

/**
 * Class WorkflowPilotGapTable
 *
 * Calendar days of the portal the diagnostics of the start did not cover: one row means that at least one
 * start of that day failed to leave its marks, so every period touching the day is reported incomplete
 * instead of being counted. The day itself is the key - a day is either incomplete or it is not, and a
 * repeated failure of the same day adds nothing to the answer.
 *
 * The table has no retention of its own: a row of a gap must not disappear before the diagnostics of its
 * own period, otherwise a period would silently turn complete.
 *
 * DO NOT WRITE ANYTHING BELOW THIS
 *
 * <<< ORMENTITYANNOTATION
 * @method static EO_WorkflowPilotGap_Query query()
 * @method static EO_WorkflowPilotGap_Result getByPrimary($primary, array $parameters = [])
 * @method static EO_WorkflowPilotGap_Result getById($id)
 * @method static EO_WorkflowPilotGap_Result getList(array $parameters = [])
 * @method static EO_WorkflowPilotGap_Entity getEntity()
 * @method static \Bitrix\Bizproc\Internal\Model\Pilot\EO_WorkflowPilotGap createObject($setDefaultValues = true)
 * @method static \Bitrix\Bizproc\Internal\Model\Pilot\EO_WorkflowPilotGap_Collection createCollection()
 * @method static \Bitrix\Bizproc\Internal\Model\Pilot\EO_WorkflowPilotGap wakeUpObject($row)
 * @method static \Bitrix\Bizproc\Internal\Model\Pilot\EO_WorkflowPilotGap_Collection wakeUpCollection($rows)
 */
final class WorkflowPilotGapTable extends DataManager
{
	public static function getTableName(): string
	{
		return 'b_bp_workflow_pilot_gap';
	}

	public static function getMap(): array
	{
		return [
			(new DateField('FAILURE_DAY'))
				->configurePrimary()
			,
			(new DatetimeField('RECORDED_AT'))
				->configureRequired()
			,
		];
	}
}
