<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Trigger\Model;

use Bitrix\Main\Entity\IntegerField;
use Bitrix\Main\Entity\StringField;
use Bitrix\Main\Entity\DataManager;
use Bitrix\Main\ORM\Fields\DatetimeField;

/**
 * Class ProgressTriggerTable
 *
 * DO NOT WRITE ANYTHING BELOW THIS
 *
 * <<< ORMENTITYANNOTATION
 * @method static EO_ProgressTrigger_Query query()
 * @method static EO_ProgressTrigger_Result getByPrimary($primary, array $parameters = [])
 * @method static EO_ProgressTrigger_Result getById($id)
 * @method static EO_ProgressTrigger_Result getList(array $parameters = [])
 * @method static EO_ProgressTrigger_Entity getEntity()
 * @method static \Bitrix\AiAssistant\Trigger\Model\EO_ProgressTrigger createObject($setDefaultValues = true)
 * @method static \Bitrix\AiAssistant\Trigger\Model\EO_ProgressTrigger_Collection createCollection()
 * @method static \Bitrix\AiAssistant\Trigger\Model\EO_ProgressTrigger wakeUpObject($row)
 * @method static \Bitrix\AiAssistant\Trigger\Model\EO_ProgressTrigger_Collection wakeUpCollection($rows)
 */
class ProgressTriggerTable extends DataManager
{
	public static function getTableName(): string
	{
		return 'b_aiassistant_trigger_progress';
	}

	public static function getMap(): array
	{
		return [
			(new IntegerField('ID'))
				->configureAutocomplete()
				->configurePrimary(),

			(new IntegerField('USER_ID'))
				->configureRequired(),

			(new IntegerField('TRIGGER_ID'))
				->configureRequired(),

			(new DateTimeField('DATE_START'))
				->configureRequired(),

			(new DateTimeField('DATE_EDIT'))
				->configureRequired(),

			(new IntegerField('STATUS'))
				->configureRequired(),
		];
	}
}
