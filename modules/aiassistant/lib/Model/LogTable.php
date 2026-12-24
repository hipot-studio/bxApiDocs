<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Model;

use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Data\Internal\DeleteByFilterTrait;
use Bitrix\Main\ORM\Fields\ArrayField;
use Bitrix\Main\ORM\Fields\DatetimeField;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\StringField;
use Bitrix\Main\Type\DateTime;

/**
 * Class LogTable
 *
 * DO NOT WRITE ANYTHING BELOW THIS
 *
 * <<< ORMENTITYANNOTATION
 * @method static EO_Log_Query query()
 * @method static EO_Log_Result getByPrimary($primary, array $parameters = [])
 * @method static EO_Log_Result getById($id)
 * @method static EO_Log_Result getList(array $parameters = [])
 * @method static EO_Log_Entity getEntity()
 * @method static \Bitrix\AiAssistant\Model\EO_Log createObject($setDefaultValues = true)
 * @method static \Bitrix\AiAssistant\Model\EO_Log_Collection createCollection()
 * @method static \Bitrix\AiAssistant\Model\EO_Log wakeUpObject($row)
 * @method static \Bitrix\AiAssistant\Model\EO_Log_Collection wakeUpCollection($rows)
 */
class LogTable extends DataManager
{
	use DeleteByFilterTrait;

	public static function getTableName(): string
	{
		return 'b_aiassistant_log';
	}

	public static function getMap(): array
	{
		return [
			(new IntegerField('ID'))
				->configurePrimary()
				->configureAutocomplete(),

			(new IntegerField('USER_ID')),

			(new StringField('LOG_TYPE'))
				->configureRequired()
				->configureSize(100),

			(new StringField('ENTITY_TYPE'))
				->configureSize(100),

			(new IntegerField('ENTITY_ID')),

			(new ArrayField('DATA'))
				->configureSerializationJson(),

			(new DatetimeField('CREATED_AT'))
				->configureRequired()
				->configureDefaultValue(static function () {
					return new DateTime();
				}),

			(new DatetimeField('UPDATED_AT')),
		];
	}
}

