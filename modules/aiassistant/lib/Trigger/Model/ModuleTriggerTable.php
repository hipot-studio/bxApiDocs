<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Trigger\Model;

use Bitrix\Main\Entity\IntegerField;
use Bitrix\Main\Entity\StringField;
use Bitrix\Main\Entity\DataManager;
use Bitrix\Main\ORM\Data\Internal\DeleteByFilterTrait;

/**
 * Class ModuleTriggerTable
 *
 * DO NOT WRITE ANYTHING BELOW THIS
 *
 * <<< ORMENTITYANNOTATION
 * @method static EO_ModuleTrigger_Query query()
 * @method static EO_ModuleTrigger_Result getByPrimary($primary, array $parameters = [])
 * @method static EO_ModuleTrigger_Result getById($id)
 * @method static EO_ModuleTrigger_Result getList(array $parameters = [])
 * @method static EO_ModuleTrigger_Entity getEntity()
 * @method static \Bitrix\AiAssistant\Trigger\Model\EO_ModuleTrigger createObject($setDefaultValues = true)
 * @method static \Bitrix\AiAssistant\Trigger\Model\EO_ModuleTrigger_Collection createCollection()
 * @method static \Bitrix\AiAssistant\Trigger\Model\EO_ModuleTrigger wakeUpObject($row)
 * @method static \Bitrix\AiAssistant\Trigger\Model\EO_ModuleTrigger_Collection wakeUpCollection($rows)
 */
class ModuleTriggerTable extends DataManager
{
	use DeleteByFilterTrait;

	public static function getTableName(): string
	{
		return 'b_aiassistant_trigger_module';
	}

	public static function getMap(): array
	{
		return [
			(new IntegerField('TRIGGER_ID'))
				->configureRequired()
				->configurePrimary(),

			(new StringField('MODULE'))
				->configureRequired()
				->configurePrimary(),

			(new StringField('URL'))
				->configureDefaultValue('')
				->configurePrimary(),
		];
	}
}
