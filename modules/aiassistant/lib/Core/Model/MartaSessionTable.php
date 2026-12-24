<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Model;

use Bitrix\Main\Entity\DataManager;
use Bitrix\Main\ORM\Data\Internal\DeleteByFilterTrait;
use Bitrix\Main\ORM\Fields\DatetimeField;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\StringField;

/**
 * Class MartaSessionTable
 *
 * DO NOT WRITE ANYTHING BELOW THIS
 *
 * <<< ORMENTITYANNOTATION
 * @method static EO_MartaSession_Query query()
 * @method static EO_MartaSession_Result getByPrimary($primary, array $parameters = [])
 * @method static EO_MartaSession_Result getById($id)
 * @method static EO_MartaSession_Result getList(array $parameters = [])
 * @method static EO_MartaSession_Entity getEntity()
 * @method static \Bitrix\AiAssistant\Core\Model\EO_MartaSession createObject($setDefaultValues = true)
 * @method static \Bitrix\AiAssistant\Core\Model\EO_MartaSession_Collection createCollection()
 * @method static \Bitrix\AiAssistant\Core\Model\EO_MartaSession wakeUpObject($row)
 * @method static \Bitrix\AiAssistant\Core\Model\EO_MartaSession_Collection wakeUpCollection($rows)
 */
class MartaSessionTable extends DataManager
{
	use DeleteByFilterTrait;

	public static function getTableName()
	{
		return 'b_aiassistant_session';
	}

	public static function getMap()
	{
		return [
			(new StringField('CONTEXT_ID'))
				->configurePrimary()
				->configureRequired()
				->configureSize(36),

			(new IntegerField('CHAT_ID'))
				->configureRequired(),

			(new IntegerField('USER_ID'))
				->configureRequired(),

			(new IntegerField('MESSAGE_ID'))
				->configureRequired(),

			(new IntegerField('AGENT_MESSAGE_ID'))
				->configureNullable(),

			(new IntegerField('BOT_ID'))
				->configureNullable(),

			(new StringField('ORIGIN_TYPE'))
				->configureNullable()
				->configureSize(20),

			(new IntegerField('ORIGIN_ID'))
				->configureSize(8)
				->configureNullable(),

			(new StringField('TERMINAL_OUTCOME'))
				->configureNullable()
				->configureSize(20),

			(new DatetimeField('CREATED_AT'))
				->configureRequired(),

			(new DatetimeField('EXPIRES_AT'))
				->configureRequired(),
		];
	}
}
