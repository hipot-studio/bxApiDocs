<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Model\Trigger;

use Bitrix\Bizproc\Workflow\Template\Entity\WorkflowTemplateTable;
use Bitrix\Main\ORM;
use Bitrix\Main\ORM\Data\AddStrategy\Trait\AddMergeTrait;
use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Fields\Validators\LengthValidator;

/**
 * Selection keys of the trigger rows: an event that names a key starts only the triggers stored with it.
 *
 * DO NOT WRITE ANYTHING BELOW THIS
 *
 * <<< ORMENTITYANNOTATION
 * @method static EO_WorkflowTemplateTriggerKey_Query query()
 * @method static EO_WorkflowTemplateTriggerKey_Result getByPrimary($primary, array $parameters = [])
 * @method static EO_WorkflowTemplateTriggerKey_Result getById($id)
 * @method static EO_WorkflowTemplateTriggerKey_Result getList(array $parameters = [])
 * @method static EO_WorkflowTemplateTriggerKey_Entity getEntity()
 * @method static \Bitrix\Bizproc\Internal\Model\Trigger\EO_WorkflowTemplateTriggerKey createObject($setDefaultValues = true)
 * @method static \Bitrix\Bizproc\Internal\Model\Trigger\EO_WorkflowTemplateTriggerKey_Collection createCollection()
 * @method static \Bitrix\Bizproc\Internal\Model\Trigger\EO_WorkflowTemplateTriggerKey wakeUpObject($row)
 * @method static \Bitrix\Bizproc\Internal\Model\Trigger\EO_WorkflowTemplateTriggerKey_Collection wakeUpCollection($rows)
 */
class WorkflowTemplateTriggerKeyTable extends DataManager
{
	use AddMergeTrait;
	use ORM\Data\Internal\DeleteByFilterTrait;

	public static function getTableName(): string
	{
		return 'b_bp_workflow_template_trigger_key';
	}

	public static function getMap(): array
	{
		return [
			(new ORM\Fields\IntegerField('TEMPLATE_ID'))
				->configurePrimary()
				->configureRequired()
			,
			(new ORM\Fields\StringField('TRIGGER_NAME'))
				->configurePrimary()
				->configureRequired()
				->addValidator(new LengthValidator(1, 128))
			,
			(new ORM\Fields\StringField('TRIGGER_TYPE'))
				->configureRequired()
				->addValidator(new LengthValidator(1, 128))
			,
			(new ORM\Fields\StringField('SELECTION_KEY'))
				->configureRequired()
				->addValidator(new LengthValidator(1, 128))
			,
			new ORM\Fields\Relations\Reference(
				'TEMPLATE',
				WorkflowTemplateTable::class,
				ORM\Query\Join::on('this.TEMPLATE_ID', 'ref.ID'),
				['join_type' => 'INNER'],
			),
		];
	}
}
