<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Trigger\Model;

use Bitrix\Main\Entity\IntegerField;
use Bitrix\Main\Entity\StringField;
use Bitrix\Main\Entity\DataManager;
use Bitrix\Main\ORM\Data\Internal\DeleteByFilterTrait;

/**
 * Class AccessTriggerTable
 *
 * DO NOT WRITE ANYTHING BELOW THIS
 *
 * <<< ORMENTITYANNOTATION
 * @method static EO_AccessTrigger_Query query()
 * @method static EO_AccessTrigger_Result getByPrimary($primary, array $parameters = [])
 * @method static EO_AccessTrigger_Result getById($id)
 * @method static EO_AccessTrigger_Result getList(array $parameters = [])
 * @method static EO_AccessTrigger_Entity getEntity()
 * @method static \Bitrix\AiAssistant\Trigger\Model\EO_AccessTrigger createObject($setDefaultValues = true)
 * @method static \Bitrix\AiAssistant\Trigger\Model\EO_AccessTrigger_Collection createCollection()
 * @method static \Bitrix\AiAssistant\Trigger\Model\EO_AccessTrigger wakeUpObject($row)
 * @method static \Bitrix\AiAssistant\Trigger\Model\EO_AccessTrigger_Collection wakeUpCollection($rows)
 */
class AccessTriggerTable extends DataManager
{
	use DeleteByFilterTrait;

	public static function getTableName(): string
	{
		return 'b_aiassistant_trigger_access';
	}

	public static function getMap(): array
	{
		return [
			(new IntegerField('TRIGGER_ID'))
				->configureRequired()
				->configurePrimary(),

			(new StringField('ACCESS_CODE'))
				->configureRequired()
				->configurePrimary(),
		];
	}
}
