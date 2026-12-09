<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Model;

use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Data\Internal\DeleteByFilterTrait;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\StringField;

/**
 * Permissions of workflow participants.
 *
 * Fields:
 * <ul>
 * <li> ID int mandatory
 * <li> WORKFLOW_ID string(32) mandatory
 * <li> OBJECT_ID string(64) optional
 * <li> PERMISSION string(64) optional
 * </ul>
 *
 * DO NOT WRITE ANYTHING BELOW THIS
 *
 * <<< ORMENTITYANNOTATION
 * @method static EO_WorkflowPermissions_Query query()
 * @method static EO_WorkflowPermissions_Result getByPrimary($primary, array $parameters = [])
 * @method static EO_WorkflowPermissions_Result getById($id)
 * @method static EO_WorkflowPermissions_Result getList(array $parameters = [])
 * @method static EO_WorkflowPermissions_Entity getEntity()
 * @method static \Bitrix\Bizproc\Internal\Model\EO_WorkflowPermissions createObject($setDefaultValues = true)
 * @method static \Bitrix\Bizproc\Internal\Model\EO_WorkflowPermissions_Collection createCollection()
 * @method static \Bitrix\Bizproc\Internal\Model\EO_WorkflowPermissions wakeUpObject($row)
 * @method static \Bitrix\Bizproc\Internal\Model\EO_WorkflowPermissions_Collection wakeUpCollection($rows)
 */
final class WorkflowPermissionsTable extends DataManager
{
	use DeleteByFilterTrait;

	public static function getTableName(): string
	{
		return 'b_bp_workflow_permissions';
	}

	/**
	 * Query cache is not used for this table, so skip managed cache cleaning on every write.
	 *
	 * @return bool
	 */
	public static function isCacheable(): bool
	{
		return false;
	}

	public static function getMap(): array
	{
		return [
			(new IntegerField('ID'))
				->configurePrimary()
				->configureAutocomplete()
			,
			(new StringField('WORKFLOW_ID'))
				->configureSize(32)
				->configureRequired()
			,
			(new StringField('OBJECT_ID'))
				->configureSize(64)
			,
			(new StringField('PERMISSION'))
				->configureSize(64)
			,
		];
	}
}
