<?php

namespace Bitrix\Sign\Internal\Document;

use Bitrix\Main\Entity;
use Bitrix\Main\ORM\Fields\ArrayField;
use Bitrix\Main\ORM\Fields\DatetimeField;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\StringField;
use Bitrix\Main\ORM\Fields\Validators\LengthValidator;

/**
 * Class WizardOperationTable
 *
 * DO NOT WRITE ANYTHING BELOW THIS
 *
 * <<< ORMENTITYANNOTATION
 * @method static EO_WizardOperation_Query query()
 * @method static EO_WizardOperation_Result getByPrimary($primary, array $parameters = [])
 * @method static EO_WizardOperation_Result getById($id)
 * @method static EO_WizardOperation_Result getList(array $parameters = [])
 * @method static EO_WizardOperation_Entity getEntity()
 * @method static \Bitrix\Sign\Internal\Document\EO_WizardOperation createObject($setDefaultValues = true)
 * @method static \Bitrix\Sign\Internal\Document\EO_WizardOperation_Collection createCollection()
 * @method static \Bitrix\Sign\Internal\Document\EO_WizardOperation wakeUpObject($row)
 * @method static \Bitrix\Sign\Internal\Document\EO_WizardOperation_Collection wakeUpCollection($rows)
 */
class WizardOperationTable extends Entity\DataManager
{
	public static function getTableName(): string
	{
		return 'b_sign_wizard_operation';
	}

	public static function getMap(): array
	{
		return [
			(new IntegerField('ID'))
				->configurePrimary()
				->configureAutocomplete()
			,
			(new IntegerField('CREATED_BY'))
				->configureRequired()
			,
			(new StringField('REQUEST_ID'))
				->configureRequired()
				->addValidator(new LengthValidator(1, 36))
			,
			(new StringField('PAYLOAD_HASH'))
				->configureRequired()
				->addValidator(new LengthValidator(64, 64))
			,
			(new ArrayField('SIGNER_IDS'))
				->configureDefaultValue([])
			,
			(new ArrayField('RECIPIENT_IDS'))
				->configureDefaultValue([])
			,
			(new StringField('STATUS'))
				->configureRequired()
				->addValidator(new LengthValidator(1, 20))
			,
			(new StringField('SIGNING_STATE'))
				->configureRequired()
				->addValidator(new LengthValidator(1, 20))
			,
			(new StringField('SIGNING_ERROR'))
				->configureNullable()
				->addValidator(new LengthValidator(null, 255))
			,
			(new StringField('HAND_OUT_STATE'))
				->configureRequired()
				->addValidator(new LengthValidator(1, 20))
			,
			(new StringField('HAND_OUT_ERROR'))
				->configureNullable()
				->addValidator(new LengthValidator(null, 255))
			,
			(new IntegerField('HAND_OUT_ID'))
				->configureNullable()
			,
			(new IntegerField('HAND_OUT_ATTEMPT_COUNT'))
				->configureRequired()
				->configureDefaultValue(0)
			,
			(new DatetimeField('HAND_OUT_NEXT_ATTEMPT_AT'))
				->configureNullable()
			,
			(new DatetimeField('CREATED_AT'))
				->configureRequired()
			,
			(new DatetimeField('CLAIMED_AT'))
				->configureNullable()
			,
			(new StringField('CLAIM_TOKEN'))
				->configureNullable()
				->addValidator(new LengthValidator(null, 64))
			,
		];
	}
}
