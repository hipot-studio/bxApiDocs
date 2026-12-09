<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Model\LastValues;

use Bitrix\Bizproc\Workflow\Template\UpdateByFilterTrait;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Data\Internal\DeleteByFilterTrait;
use Bitrix\Main\ORM\Fields\DatetimeField;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\StringField;
use Bitrix\Main\ORM\Fields\TextField;
use Bitrix\Main\SystemException;

/**
 * Class WorkflowLastValuesTable
 *
 * Values of accepted trigger events and finished classic runs. ID orders captures; replay payloads
 * are frozen after publication, while VALUES_DATA can be enriched by the same workflow.
 *
 * DO NOT WRITE ANYTHING BELOW THIS
 *
 * <<< ORMENTITYANNOTATION
 * @method static EO_WorkflowLastValues_Query query()
 * @method static EO_WorkflowLastValues_Result getByPrimary($primary, array $parameters = [])
 * @method static EO_WorkflowLastValues_Result getById($id)
 * @method static EO_WorkflowLastValues_Result getList(array $parameters = [])
 * @method static EO_WorkflowLastValues_Entity getEntity()
 * @method static \Bitrix\Bizproc\Internal\Model\LastValues\EO_WorkflowLastValues createObject($setDefaultValues = true)
 * @method static \Bitrix\Bizproc\Internal\Model\LastValues\EO_WorkflowLastValues_Collection createCollection()
 * @method static \Bitrix\Bizproc\Internal\Model\LastValues\EO_WorkflowLastValues wakeUpObject($row)
 * @method static \Bitrix\Bizproc\Internal\Model\LastValues\EO_WorkflowLastValues_Collection wakeUpCollection($rows)
 */
class WorkflowLastValuesTable extends DataManager
{
	use DeleteByFilterTrait;
	use UpdateByFilterTrait;

	public static function getTableName(): string
	{
		return 'b_bp_workflow_last_values';
	}

	/**
	 * @throws ArgumentException
	 * @throws SystemException
	 */
	public static function getMap(): array
	{
		return [
			(new IntegerField('ID'))
				->configurePrimary()
				->configureAutocomplete()
			,
			(new IntegerField('TEMPLATE_ID'))
				->configureRequired()
			,
			(new DatetimeField('VERSION_KEY'))
				->configureRequired()
			,
			(new StringField('BLOCK_ID'))
				->configureSize(255)
				->configureDefaultValue('')
			,
			(new StringField('VERSION_HASH'))
				->configureSize(64)
				->configureNullable()
			,
			(new StringField('CAPTURE_KIND'))
				->configureSize(16)
				->configureDefaultValue('terminal')
			,
			(new StringField('CAPTURE_STATE'))
				->configureSize(16)
				->configureDefaultValue('ready')
			,
			(new DatetimeField('TRIGGERED_AT'))
				->configureNullable()
			,
			(new StringField('WORKFLOW_ID'))
				->configureNullable()
				->configureSize(32)
			,
			(new StringField('MODULE_ID'))
				->configureNullable()
				->configureSize(32)
			,
			(new StringField('ENTITY'))
				->configureNullable()
				->configureSize(64)
			,
			(new StringField('DOCUMENT_ID'))
				->configureNullable()
				->configureSize(128)
			,
			(new IntegerField('STATUS'))
				->configureDefaultValue(0)
			,
			(new DatetimeField('COMPLETED_AT'))
				->configureNullable()
			,
			(new DatetimeField('UPDATED_AT'))
				->configureRequired()
			,
			(new TextField('TRIGGER_VALUES_DATA'))
				->configureNullable()
			,
			(new TextField('DOCUMENT_DATA'))
				->configureNullable()
			,
			(new TextField('SCHEMA_DATA'))
				->configureNullable()
			,
			(new TextField('OMITTED_DATA'))
				->configureNullable()
			,
			(new TextField('VALUES_DATA'))
				->configureRequired()
			,
		];
	}
}
