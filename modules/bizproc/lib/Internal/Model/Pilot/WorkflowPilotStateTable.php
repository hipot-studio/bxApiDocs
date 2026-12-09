<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Model\Pilot;

use Bitrix\Bizproc\Workflow\Entity\WorkflowStateTable;
use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Data\Internal\DeleteByFilterTrait;
use Bitrix\Main\ORM\Fields\BooleanField;
use Bitrix\Main\ORM\Fields\DatetimeField;
use Bitrix\Main\ORM\Fields\Relations\Reference;
use Bitrix\Main\ORM\Fields\StringField;
use Bitrix\Main\ORM\Query\Join;

/**
 * Class WorkflowPilotStateTable
 *
 * Why the version choice ended up on this instance: one row per started workflow, written where the
 * membership in the pilot audience was really asked about. The table is a companion of
 * b_bp_workflow_state and not a set of columns on it - altering a table of that size brought an update
 * down once already.
 *
 * STARTED_AT is the moment of the start the instance was created with, kept here instead of being read
 * from the state: the range of a period is what the reader walks, and a range over a column of another
 * table cannot be an index. It allows null for the rows of a stand that carried the table before the
 * column existed; such rows belong to no period and the reader passes them by.
 *
 * SCHEME_REVISION is as wide as the fingerprint of a scheme and an empty one is legal: a template whose
 * common scheme was never fingerprinted answers with emptiness, and that answer is stored as it is.
 *
 * WorkflowStateTable declares no reference back: nothing reads the marks from the state, and its field
 * map, unfolded whole by the card of a process and by the comments of the mobile, keeps the diagnostics
 * out of the answers of the product by simply not naming it.
 *
 * DO NOT WRITE ANYTHING BELOW THIS
 *
 * <<< ORMENTITYANNOTATION
 * @method static EO_WorkflowPilotState_Query query()
 * @method static EO_WorkflowPilotState_Result getByPrimary($primary, array $parameters = [])
 * @method static EO_WorkflowPilotState_Result getById($id)
 * @method static EO_WorkflowPilotState_Result getList(array $parameters = [])
 * @method static EO_WorkflowPilotState_Entity getEntity()
 * @method static \Bitrix\Bizproc\Internal\Model\Pilot\EO_WorkflowPilotState createObject($setDefaultValues = true)
 * @method static \Bitrix\Bizproc\Internal\Model\Pilot\EO_WorkflowPilotState_Collection createCollection()
 * @method static \Bitrix\Bizproc\Internal\Model\Pilot\EO_WorkflowPilotState wakeUpObject($row)
 * @method static \Bitrix\Bizproc\Internal\Model\Pilot\EO_WorkflowPilotState_Collection wakeUpCollection($rows)
 */
final class WorkflowPilotStateTable extends DataManager
{
	use DeleteByFilterTrait;

	public static function getTableName(): string
	{
		return 'b_bp_workflow_pilot_state';
	}

	public static function getMap(): array
	{
		return [
			(new StringField('WORKFLOW_ID'))
				->configurePrimary()
				->configureSize(32)
			,
			(new DatetimeField('STARTED_AT')),
			(new BooleanField('IS_PILOT_SCHEME'))
				->configureValues('N', 'Y')
				->configureRequired()
			,
			(new StringField('PILOT_AUDIENCE_MATCH'))
				->configureRequired()
				->configureSize(20)
			,
			(new StringField('SCHEME_REVISION'))
				->configureSize(64)
			,
			(new StringField('SURFACE'))
				->configureSize(50)
			,
			(new Reference('STATE', WorkflowStateTable::class, Join::on('this.WORKFLOW_ID', 'ref.ID'))),
		];
	}

	public static function deleteByWorkflowId(string $workflowId): void
	{
		if ($workflowId === '')
		{
			return;
		}

		static::deleteByFilter(['=WORKFLOW_ID' => $workflowId]);
	}

	/**
	 * @param string[] $workflowIds
	 */
	public static function deleteByWorkflowIds(array $workflowIds): void
	{
		$workflowIds = array_values(array_filter($workflowIds, static fn($id): bool => (string)$id !== ''));
		if ($workflowIds === [])
		{
			return;
		}

		static::deleteByFilter(['@WORKFLOW_ID' => $workflowIds]);
	}
}
