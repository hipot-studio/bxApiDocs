<?php

namespace Bitrix\BIConnector\Internal\Model;

use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Data\Internal\DeleteByFilterTrait;
use Bitrix\Main\ORM\Fields\DatetimeField;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\StringField;
use Bitrix\Main\ORM\Fields\Validators\LengthValidator;
use Bitrix\Main\Type\DateTime;

/**
 * Class TableLinkTable
 *
 * DO NOT WRITE ANYTHING BELOW THIS
 *
 * <<< ORMENTITYANNOTATION
 * @method static EO_TableLink_Query query()
 * @method static EO_TableLink_Result getByPrimary($primary, array $parameters = [])
 * @method static EO_TableLink_Result getById($id)
 * @method static EO_TableLink_Result getList(array $parameters = [])
 * @method static EO_TableLink_Entity getEntity()
 * @method static \Bitrix\BIConnector\Internal\Model\EO_TableLink createObject($setDefaultValues = true)
 * @method static \Bitrix\BIConnector\Internal\Model\EO_TableLink_Collection createCollection()
 * @method static \Bitrix\BIConnector\Internal\Model\EO_TableLink wakeUpObject($row)
 * @method static \Bitrix\BIConnector\Internal\Model\EO_TableLink_Collection wakeUpCollection($rows)
 */
final class TableLinkTable extends DataManager
{
	use DeleteByFilterTrait;

	public static function getTableName(): string
	{
		return 'b_biconnector_table_link';
	}

	public static function getMap(): array
	{
		return [
			(new IntegerField('ID'))
				->configurePrimary()
				->configureAutocomplete(),
			(new StringField('TABLE_CODE'))
				->configureRequired()
				->addValidator(new LengthValidator(null, 250)),
			(new StringField('FIELD_CODE'))
				->configureRequired()
				->addValidator(new LengthValidator(null, 250)),
			(new StringField('PARENT_TABLE_CODE'))
				->configureRequired()
				->addValidator(new LengthValidator(null, 250)),
			(new StringField('PARENT_FIELD_CODE'))
				->configureRequired()
				->addValidator(new LengthValidator(null, 250)),
			(new IntegerField('CREATED_BY_ID'))
				->configureDefaultValue(0),
			(new IntegerField('UPDATED_BY_ID'))
				->configureDefaultValue(0),
			(new DatetimeField('DATE_CREATE'))
				->configureRequired()
				->configureDefaultValue(static fn() => new DateTime()),
			(new DatetimeField('DATE_MODIFY'))
				->configureRequired()
				->configureDefaultValue(static fn() => new DateTime()),
		];
	}
}
