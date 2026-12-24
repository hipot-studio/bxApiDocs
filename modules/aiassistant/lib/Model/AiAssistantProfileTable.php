<?php

namespace Bitrix\AiAssistant\Model;

use Bitrix\AiAssistant\Context\Model\AiAssistantProfile;
use Bitrix\Main\ORM\Data\Internal\DeleteByFilterTrait;
use Bitrix\Main\ORM\Fields\ArrayField;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Fields\DatetimeField;
use Bitrix\Main\ORM\Fields\EnumField;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\StringField;

/**
 * Class MartaProfileTable
 *
 * DO NOT WRITE ANYTHING BELOW THIS
 *
 * <<< ORMENTITYANNOTATION
 * @method static EO_AiAssistantProfile_Query query()
 * @method static EO_AiAssistantProfile_Result getByPrimary($primary, array $parameters = [])
 * @method static EO_AiAssistantProfile_Result getById($id)
 * @method static EO_AiAssistantProfile_Result getList(array $parameters = [])
 * @method static EO_AiAssistantProfile_Entity getEntity()
 * @method static \Bitrix\AiAssistant\Context\Model\AiAssistantProfile createObject($setDefaultValues = true)
 * @method static \Bitrix\AiAssistant\Model\EO_AiAssistantProfile_Collection createCollection()
 * @method static \Bitrix\AiAssistant\Context\Model\AiAssistantProfile wakeUpObject($row)
 * @method static \Bitrix\AiAssistant\Model\EO_AiAssistantProfile_Collection wakeUpCollection($rows)
 */
class AiAssistantProfileTable extends DataManager
{
	use DeleteByFilterTrait;

	public static function getTableName(): string
	{
		return 'b_aiassistant_profile';
	}

	public static function getObjectClass()
	{
		return AiAssistantProfile::class;
	}

	public static function getMap(): array
	{
		return [
			(new IntegerField('ID'))
				->configurePrimary()
				->configureAutocomplete()
				->configureTitle('ID'),
			(new StringField('MODULE_ID'))
				->configureTitle('Module ID'),
			(new StringField('ENTITY_TYPE'))
				->configureRequired()
				->configureTitle('Entity Type'),
			(new StringField('ENTITY_ID'))
				->configureRequired()
				->configureTitle('Entity ID'),
			(new StringField('BLOCK_TYPE'))
				->configureRequired()
				->configureTitle('Block Type'),
			(new StringField('DATA_KEY'))
				->configureRequired()
				->configureTitle('Data Key'),
			(new ArrayField('DATA_VALUE'))
				->configureRequired()
				->configureSerializationJson()
				->configureTitle('Data Value (JSON)'),
			(new DatetimeField('UPDATED_AT'))
				->configureRequired()
				->configureDefaultValue(function () {
					return new DateTime();
				})
				->configureTitle('Updated At'),
			(new DatetimeField('EXPIRES_AT'))
				->configureTitle('Expires At'),
			(new EnumField('RIGHTS_MODE'))
				->configureRequired()
				->configureValues(['NO_CHECK', 'CHECK'])
				->configureDefaultValue('NO_CHECK')
				->configureTitle('Rights Mode'),
		];
	}
}
