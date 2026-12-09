<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Model;

use Bitrix\Main\ORM\Data\AddStrategy\Trait\AddMergeTrait;
use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Data\Internal\DeleteByFilterTrait;
use Bitrix\Main\ORM\Fields\DatetimeField;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\StringField;
use Bitrix\Main\ORM\Fields\TextField;
use Bitrix\Main\ORM\Fields\Validators\LengthValidator;

/**
 * The data the grid of AI agents derives from the body of a workflow template of type nodes, one row per template.
 * A row matches the body saved last or is absent.
 *
 * Fields:
 * <ul>
 * <li> TEMPLATE_ID int mandatory
 * <li> PARSER_VERSION int mandatory
 * <li> TEMPLATE_MODIFIED datetime optional - MODIFIED of the template the row was derived at
 * <li> REVISION string(64) optional - null for an empty body
 * <li> BOT_CODES text optional - JSON list of the raw bot codes of the body
 * <li> SETUP_STATE string(8) mandatory - skip or codes
 * <li> SETUP_CODES text optional - JSON list of the active setup constant codes
 * </ul>
 *
 * DO NOT WRITE ANYTHING BELOW THIS
 *
 * <<< ORMENTITYANNOTATION
 * @method static EO_WorkflowTemplateDigest_Query query()
 * @method static EO_WorkflowTemplateDigest_Result getByPrimary($primary, array $parameters = [])
 * @method static EO_WorkflowTemplateDigest_Result getById($id)
 * @method static EO_WorkflowTemplateDigest_Result getList(array $parameters = [])
 * @method static EO_WorkflowTemplateDigest_Entity getEntity()
 * @method static \Bitrix\Bizproc\Internal\Model\EO_WorkflowTemplateDigest createObject($setDefaultValues = true)
 * @method static \Bitrix\Bizproc\Internal\Model\EO_WorkflowTemplateDigest_Collection createCollection()
 * @method static \Bitrix\Bizproc\Internal\Model\EO_WorkflowTemplateDigest wakeUpObject($row)
 * @method static \Bitrix\Bizproc\Internal\Model\EO_WorkflowTemplateDigest_Collection wakeUpCollection($rows)
 */
final class WorkflowTemplateDigestTable extends DataManager
{
	use AddMergeTrait;
	use DeleteByFilterTrait;

	public const SETUP_STATE_SKIP = 'skip';
	public const SETUP_STATE_CODES = 'codes';

	public static function getTableName(): string
	{
		return 'b_bp_workflow_template_digest';
	}

	public static function getMap(): array
	{
		return [
			(new IntegerField('TEMPLATE_ID'))
				->configurePrimary()
			,
			(new IntegerField('PARSER_VERSION'))
				->configureRequired()
			,
			(new DatetimeField('TEMPLATE_MODIFIED'))
				->configureNullable()
			,
			(new StringField('REVISION'))
				->configureNullable()
				->addValidator(new LengthValidator(null, 64))
			,
			(new TextField('BOT_CODES'))
				->configureNullable()
			,
			(new StringField('SETUP_STATE'))
				->configureRequired()
				->addValidator(new LengthValidator(1, 8))
			,
			(new TextField('SETUP_CODES'))
				->configureNullable()
			,
		];
	}
}
