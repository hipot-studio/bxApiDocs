<?php

namespace Bitrix\Sign\Internal\HandOut;

use Bitrix\Main\Entity;
use Bitrix\Main\ORM\Fields\ArrayField;
use Bitrix\Main\ORM\Fields\BooleanField;
use Bitrix\Main\ORM\Fields\DatetimeField;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\StringField;
use Bitrix\Main\ORM\Fields\Validators\LengthValidator;

/**
 * Class HandOutTable
 *
 * DO NOT WRITE ANYTHING BELOW THIS
 *
 * <<< ORMENTITYANNOTATION
 * @method static EO_HandOut_Query query()
 * @method static EO_HandOut_Result getByPrimary($primary, array $parameters = [])
 * @method static EO_HandOut_Result getById($id)
 * @method static EO_HandOut_Result getList(array $parameters = [])
 * @method static EO_HandOut_Entity getEntity()
 * @method static \Bitrix\Sign\Internal\HandOut\EO_HandOut createObject($setDefaultValues = true)
 * @method static \Bitrix\Sign\Internal\HandOut\EO_HandOut_Collection createCollection()
 * @method static \Bitrix\Sign\Internal\HandOut\EO_HandOut wakeUpObject($row)
 * @method static \Bitrix\Sign\Internal\HandOut\EO_HandOut_Collection wakeUpCollection($rows)
 */
class HandOutTable extends Entity\DataManager
{
	/** the stored form of the mark of the summary: a row read as an array carries it as it is written */
	public const SUMMARY_DELIVERED_NO = 'N';
	public const SUMMARY_DELIVERED_YES = 'Y';

	public static function getTableName(): string
	{
		return 'b_sign_hand_out';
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
			(new ArrayField('TEMPLATE_IDS'))
				->configureNullable()
			,
			(new ArrayField('DOCUMENT_IDS'))
				->configureNullable()
			,
			(new IntegerField('WIZARD_OPERATION_ID'))
				->configureNullable()
			,
			(new StringField('DELIVERY_METHODS'))
				->configureRequired()
				->addValidator(new LengthValidator(1, 50))
			,
			(new IntegerField('RECIPIENT_COUNT'))
				->configureRequired()
			,
			(new IntegerField('DOCUMENT_COUNT'))
				->configureRequired()
			,
			(new StringField('STATUS'))
				->configureRequired()
				->addValidator(new LengthValidator(1, 20))
			,
			(new DatetimeField('QUEUED_AT'))
				->configureRequired()
			,
			(new DatetimeField('EXPIRES_AT'))
				->configureRequired()
			,
			(new DatetimeField('CLOSED_AT'))
				->configureNullable()
			,
			(new BooleanField('SUMMARY_DELIVERED'))
				->configureRequired()
				->configureValues(self::SUMMARY_DELIVERED_NO, self::SUMMARY_DELIVERED_YES)
				->configureDefaultValue(false)
			,
			(new StringField('ARCHIVE_STATUS'))
				->configureNullable()
				->addValidator(new LengthValidator(1, 20))
			,
			(new DatetimeField('ARCHIVE_STARTED_AT'))
				->configureNullable()
			,
			(new IntegerField('ARCHIVE_FILE_ID'))
				->configureNullable()
			,
			(new IntegerField('ARCHIVE_ATTEMPT_COUNT'))
				->configureRequired()
				->configureDefaultValue(0)
			,
		];
	}
}
