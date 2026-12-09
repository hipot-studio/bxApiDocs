<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Model;

use Bitrix\Main\ORM\Data\AddStrategy\Contract\AddStrategy;
use Bitrix\Main\ORM\Data\AddStrategy\InsertIgnore;
use Bitrix\Main\ORM\Data\AddStrategy\Trait\AddInsertIgnoreTrait;
use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\StringField;

/**
 * Numeric identifiers of workflows; WORKFLOW_ID is unique.
 *
 * Fields:
 * <ul>
 * <li> ID int mandatory
 * <li> WORKFLOW_ID string(32) mandatory unique
 * </ul>
 *
 * DO NOT WRITE ANYTHING BELOW THIS
 *
 * <<< ORMENTITYANNOTATION
 * @method static EO_WorkflowStateIdentify_Query query()
 * @method static EO_WorkflowStateIdentify_Result getByPrimary($primary, array $parameters = [])
 * @method static EO_WorkflowStateIdentify_Result getById($id)
 * @method static EO_WorkflowStateIdentify_Result getList(array $parameters = [])
 * @method static EO_WorkflowStateIdentify_Entity getEntity()
 * @method static \Bitrix\Bizproc\Internal\Model\EO_WorkflowStateIdentify createObject($setDefaultValues = true)
 * @method static \Bitrix\Bizproc\Internal\Model\EO_WorkflowStateIdentify_Collection createCollection()
 * @method static \Bitrix\Bizproc\Internal\Model\EO_WorkflowStateIdentify wakeUpObject($row)
 * @method static \Bitrix\Bizproc\Internal\Model\EO_WorkflowStateIdentify_Collection wakeUpCollection($rows)
 */
final class WorkflowStateIdentifyTable extends DataManager
{
	use AddInsertIgnoreTrait;

	public static function getTableName(): string
	{
		return 'b_bp_workflow_state_identify';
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
		];
	}

	protected static function getInsertIgnoreStrategy(): AddStrategy
	{
		// Without explicit unique fields the existing row would be guessed by ID without a WORKFLOW_ID filter
		return new InsertIgnore(self::getEntity(), ['WORKFLOW_ID']);
	}
}
