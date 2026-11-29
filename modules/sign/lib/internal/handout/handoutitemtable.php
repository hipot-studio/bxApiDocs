<?php

namespace Bitrix\Sign\Internal\HandOut;

use Bitrix\Main\Entity;
use Bitrix\Main\ORM\Fields\ArrayField;
use Bitrix\Main\ORM\Fields\BooleanField;
use Bitrix\Main\ORM\Fields\DatetimeField;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\StringField;
use Bitrix\Main\ORM\Fields\Validators\LengthValidator;
use Bitrix\Sign\Trait\ORM\UpdateByFilterTrait;

/**
 * Class HandOutItemTable
 *
 * DO NOT WRITE ANYTHING BELOW THIS
 *
 * <<< ORMENTITYANNOTATION
 * @method static EO_HandOutItem_Query query()
 * @method static EO_HandOutItem_Result getByPrimary($primary, array $parameters = [])
 * @method static EO_HandOutItem_Result getById($id)
 * @method static EO_HandOutItem_Result getList(array $parameters = [])
 * @method static EO_HandOutItem_Entity getEntity()
 * @method static \Bitrix\Sign\Internal\HandOut\EO_HandOutItem createObject($setDefaultValues = true)
 * @method static \Bitrix\Sign\Internal\HandOut\EO_HandOutItem_Collection createCollection()
 * @method static \Bitrix\Sign\Internal\HandOut\EO_HandOutItem wakeUpObject($row)
 * @method static \Bitrix\Sign\Internal\HandOut\EO_HandOutItem_Collection wakeUpCollection($rows)
 */
class HandOutItemTable extends Entity\DataManager
{
	use UpdateByFilterTrait;

	/** the stored form of the delivery mark: a row read as an array carries it as it is written */
	public const DELIVERED_NO = 'N';
	public const DELIVERED_YES = 'Y';

	public static function getTableName(): string
	{
		return 'b_sign_hand_out_item';
	}

	public static function getMap(): array
	{
		return [
			(new IntegerField('ID'))
				->configurePrimary()
				->configureAutocomplete()
			,
			(new IntegerField('HAND_OUT_ID'))
				->configureRequired()
			,
			(new IntegerField('USER_ID'))
				->configureRequired()
			,
			(new StringField('STATUS'))
				->configureRequired()
				->addValidator(new LengthValidator(1, 20))
			,
			(new StringField('FAILURE_REASON'))
				->configureNullable()
				->addValidator(new LengthValidator(null, 50))
			,
			(new StringField('FAILURE_DETAILS'))
				->configureNullable()
				->addValidator(new LengthValidator(null, 255))
			,
			(new DatetimeField('DATE_ISSUED'))
				->configureNullable()
			,
			(new BooleanField('DELIVERED'))
				->configureRequired()
				->configureValues(self::DELIVERED_NO, self::DELIVERED_YES)
				->configureDefaultValue(false)
			,
			(new ArrayField('DOCUMENT_RESULTS'))
				->configureNullable()
			,
		];
	}
}
