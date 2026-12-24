<?php

namespace Bitrix\AiAssistant\Model;

use Bitrix\AI\Model\PromptTable;
use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Data\Internal\DeleteByFilterTrait;
use Bitrix\Main\ORM\Fields\DatetimeField;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\StringField;
use Bitrix\Main\Type\DateTime;

/**
 * Class JwtRevocationTable
 *
 * DO NOT WRITE ANYTHING BELOW THIS
 *
 * <<< ORMENTITYANNOTATION
 * @method static EO_JwtRevocation_Query query()
 * @method static EO_JwtRevocation_Result getByPrimary($primary, array $parameters = [])
 * @method static EO_JwtRevocation_Result getById($id)
 * @method static EO_JwtRevocation_Result getList(array $parameters = [])
 * @method static EO_JwtRevocation_Entity getEntity()
 * @method static \Bitrix\AiAssistant\Model\JwtRevocation createObject($setDefaultValues = true)
 * @method static \Bitrix\AiAssistant\Model\EO_JwtRevocation_Collection createCollection()
 * @method static \Bitrix\AiAssistant\Model\JwtRevocation wakeUpObject($row)
 * @method static \Bitrix\AiAssistant\Model\EO_JwtRevocation_Collection wakeUpCollection($rows)
 */
class JwtRevocationTable extends DataManager
{
	use DeleteByFilterTrait;

	public static function getTableName(): string
	{
		return 'b_aiassistant_jwt_revocation';
	}

	public static function getObjectClass()
	{
		return JwtRevocation::class;
	}

	public static function getMap(): array
	{
		return [
			(new StringField('HASH'))
				->configurePrimary()
				->configureSize(64),
			(new StringField('AUD'))
				->configureSize(255)
				->configureRequired(),
			(new IntegerField('PUID'))
				->configureRequired(),
			(new IntegerField('IAT'))
				->configureRequired(),
			(new IntegerField('EXP'))
				->configureRequired(),
			(new DatetimeField('DATE_CREATE'))
				->configureRequired()
				->configureDefaultValue(static function () {
					return new DateTime();
				}),
			(new DatetimeField('EXPIRES_AT'))
				->configureRequired()
				->configureTitle('Expires At'),
		];
	}
}

