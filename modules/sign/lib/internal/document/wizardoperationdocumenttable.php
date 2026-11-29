<?php

namespace Bitrix\Sign\Internal\Document;

use Bitrix\Main\Entity;
use Bitrix\Main\ORM\Fields\DatetimeField;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\StringField;
use Bitrix\Main\ORM\Fields\Validators\LengthValidator;

/**
 * Class WizardOperationDocumentTable
 *
 * DO NOT WRITE ANYTHING BELOW THIS
 *
 * <<< ORMENTITYANNOTATION
 * @method static EO_WizardOperationDocument_Query query()
 * @method static EO_WizardOperationDocument_Result getByPrimary($primary, array $parameters = [])
 * @method static EO_WizardOperationDocument_Result getById($id)
 * @method static EO_WizardOperationDocument_Result getList(array $parameters = [])
 * @method static EO_WizardOperationDocument_Entity getEntity()
 * @method static \Bitrix\Sign\Internal\Document\EO_WizardOperationDocument createObject($setDefaultValues = true)
 * @method static \Bitrix\Sign\Internal\Document\EO_WizardOperationDocument_Collection createCollection()
 * @method static \Bitrix\Sign\Internal\Document\EO_WizardOperationDocument wakeUpObject($row)
 * @method static \Bitrix\Sign\Internal\Document\EO_WizardOperationDocument_Collection wakeUpCollection($rows)
 */
class WizardOperationDocumentTable extends Entity\DataManager
{
	public static function getTableName(): string
	{
		return 'b_sign_wizard_operation_document';
	}

	public static function getMap(): array
	{
		return [
			(new IntegerField('ID'))
				->configurePrimary()
				->configureAutocomplete()
			,
			(new IntegerField('WIZARD_OPERATION_ID'))
				->configureRequired()
			,
			(new IntegerField('DOCUMENT_ID'))
				->configureRequired()
			,
			(new IntegerField('POSITION'))
				->configureRequired()
			,
			(new StringField('SIGNING_STATE'))
				->configureRequired()
				->addValidator(new LengthValidator(1, 20))
			,
			(new StringField('SIGNING_ERROR'))
				->configureNullable()
				->addValidator(new LengthValidator(null, 255))
			,
			(new StringField('CONTEXT_HASH'))
				->configureNullable()
				->addValidator(new LengthValidator(64, 64))
			,
			(new IntegerField('ATTEMPT_COUNT'))
				->configureRequired()
				->configureDefaultValue(0)
			,
			(new DatetimeField('NEXT_ATTEMPT_AT'))
				->configureNullable()
			,
		];
	}
}
