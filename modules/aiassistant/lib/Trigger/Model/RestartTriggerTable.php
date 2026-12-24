<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Trigger\Model;

use Bitrix\Main\Entity\IntegerField;
use Bitrix\Main\Entity\DataManager;
use Bitrix\Main\ORM\Fields\DatetimeField;
use Bitrix\Main\ORM\Data\Internal\MergeTrait;

/**
 * Class RestartTriggerTable
 *
 * DO NOT WRITE ANYTHING BELOW THIS
 *
 * <<< ORMENTITYANNOTATION
 * @method static EO_RestartTrigger_Query query()
 * @method static EO_RestartTrigger_Result getByPrimary($primary, array $parameters = [])
 * @method static EO_RestartTrigger_Result getById($id)
 * @method static EO_RestartTrigger_Result getList(array $parameters = [])
 * @method static EO_RestartTrigger_Entity getEntity()
 * @method static \Bitrix\AiAssistant\Trigger\Model\EO_RestartTrigger createObject($setDefaultValues = true)
 * @method static \Bitrix\AiAssistant\Trigger\Model\EO_RestartTrigger_Collection createCollection()
 * @method static \Bitrix\AiAssistant\Trigger\Model\EO_RestartTrigger wakeUpObject($row)
 * @method static \Bitrix\AiAssistant\Trigger\Model\EO_RestartTrigger_Collection wakeUpCollection($rows)
 */
class RestartTriggerTable extends DataManager
{
	use MergeTrait;

	public static function getTableName(): string
	{
		return 'b_aiassistant_trigger_restart';
	}

	public static function getMap(): array
	{
		return [
			(new IntegerField('TRIGGER_ID'))
				->configurePrimary()
				->configureRequired(),

			(new IntegerField('USER_ID'))
				->configurePrimary()
				->configureRequired(),

			(new DateTimeField('FIRST_START'))
				->configureRequired(),

			(new DateTimeField('LAST_UPDATE'))
				->configureRequired(),

			(new DateTimeField('NEXT_START'))
				->configureRequired(),

			(new IntegerField('STATUS'))
				->configureRequired(),
		];
	}
}
