<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Model;

use Bitrix\Main\Entity\DataManager;
use Bitrix\Main\ORM\Data\Internal\DeleteByFilterTrait;
use Bitrix\Main\ORM\Fields\DatetimeField;
use Bitrix\Main\ORM\Fields\StringField;

/**
 * Sparse control table of user-requested generation stops: a row exists only for a turn somebody
 * asked to stop, so an ordinary generation never writes here. Keyed by the session's own context id
 * and read only by that key - the polling endpoint has one second for the whole answer.
 *
 * ACKNOWLEDGED_AT is the whole state machine: empty means the request has not been handed to Marta
 * yet, filled means it has and the interrupt is on its way.
 *
 * Class GenerationStopTable
 *
 * DO NOT WRITE ANYTHING BELOW THIS
 *
 * <<< ORMENTITYANNOTATION
 * @method static EO_GenerationStop_Query query()
 * @method static EO_GenerationStop_Result getByPrimary($primary, array $parameters = [])
 * @method static EO_GenerationStop_Result getById($id)
 * @method static EO_GenerationStop_Result getList(array $parameters = [])
 * @method static EO_GenerationStop_Entity getEntity()
 * @method static \Bitrix\AiAssistant\Core\Model\EO_GenerationStop createObject($setDefaultValues = true)
 * @method static \Bitrix\AiAssistant\Core\Model\EO_GenerationStop_Collection createCollection()
 * @method static \Bitrix\AiAssistant\Core\Model\EO_GenerationStop wakeUpObject($row)
 * @method static \Bitrix\AiAssistant\Core\Model\EO_GenerationStop_Collection wakeUpCollection($rows)
 */
class GenerationStopTable extends DataManager
{
	use DeleteByFilterTrait;

	public static function getTableName()
	{
		return 'b_aiassistant_generation_stop';
	}

	public static function getMap()
	{
		return [
			(new StringField('CONTEXT_ID'))
				->configurePrimary()
				->configureRequired()
				->configureSize(36),

			(new DatetimeField('REQUESTED_AT'))
				->configureRequired(),

			(new DatetimeField('ACKNOWLEDGED_AT'))
				->configureNullable(),
		];
	}
}
