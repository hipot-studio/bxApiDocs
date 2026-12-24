<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Trigger\Model;

use Bitrix\AiAssistant\Trigger\Enum\UrlMatchTypeEnum;
use Bitrix\Main\Entity\IntegerField;
use Bitrix\Main\Entity\StringField;
use Bitrix\Main\Entity\DataManager;
use Bitrix\Main\Entity\BooleanField;
use Bitrix\Main\ORM\Fields\Relations\Reference;
use Bitrix\Main\ORM\Query\Join;

/**
 * Class TriggerTable
 *
 * DO NOT WRITE ANYTHING BELOW THIS
 *
 * <<< ORMENTITYANNOTATION
 * @method static EO_Trigger_Query query()
 * @method static EO_Trigger_Result getByPrimary($primary, array $parameters = [])
 * @method static EO_Trigger_Result getById($id)
 * @method static EO_Trigger_Result getList(array $parameters = [])
 * @method static EO_Trigger_Entity getEntity()
 * @method static \Bitrix\AiAssistant\Trigger\Model\EO_Trigger createObject($setDefaultValues = true)
 * @method static \Bitrix\AiAssistant\Trigger\Model\EO_Trigger_Collection createCollection()
 * @method static \Bitrix\AiAssistant\Trigger\Model\EO_Trigger wakeUpObject($row)
 * @method static \Bitrix\AiAssistant\Trigger\Model\EO_Trigger_Collection wakeUpCollection($rows)
 */
class TriggerTable extends DataManager
{
	public static function getTableName(): string
	{
		return 'b_aiassistant_trigger';
	}

	public static function getMap(): array
	{
		return array_merge(
			static::getScalarMap(),
			static::getReferenceMap(),
		);
	}

	private static function getScalarMap(): array
	{
		return [
			(new IntegerField('ID'))
				->configureAutocomplete()
				->configurePrimary(),

			(new StringField('CLASS_FOR_WORK'))
				->configureRequired(),

			(new StringField('CODE'))
				->configureDefaultValue(null),

			(new StringField('MODULE_NAME'))
				->configureRequired(),

			(new StringField('RESTART_RULE'))
				->configureDefaultValue(null),

			(new IntegerField('RESTART_TIME_VALUE'))
				->configureDefaultValue(0),

			(new BooleanField('ENABLE_USER_LOCK'))
				->configureValues(0, 1)
				->configureDefaultValue(0),

			(new IntegerField('USER_LOCK_TIME'))
				->configureDefaultValue(0),

			(new BooleanField('ENABLE_CONCURRENCY_LOCK'))
				->configureValues(0, 1)
				->configureDefaultValue(0),

			(new IntegerField('CONCURRENCY_LOCK_TIME'))
				->configureDefaultValue(0),

			(new BooleanField('IS_ACTIVE'))
				->configureValues(0, 1)
				->configureDefaultValue(1),

			(new IntegerField('PRIORITY'))
				->configureDefaultValue(500),

			(new StringField('URL_MATCH_TYPE'))
				->configureDefaultValue(UrlMatchTypeEnum::DoNotCompare->value),
		];
	}

	private static function getReferenceMap(): array
	{
		return [
			(new Reference(
				'TRIGGER_PROGRESS',
				ProgressTriggerTable::class,
				Join::on('this.ID', 'ref.TRIGGER_ID')
			))->configureJoinType(Join::TYPE_LEFT),

			(new Reference(
				'TRIGGER_RESTART',
				RestartTriggerTable::class,
				Join::on('this.ID', 'ref.TRIGGER_ID')
			))->configureJoinType(Join::TYPE_LEFT),

			(new Reference(
				'TRIGGER_MODULE',
				ModuleTriggerTable::class,
				Join::on('this.ID', 'ref.TRIGGER_ID')
			))->configureJoinType(Join::TYPE_LEFT),
		];
	}
}
