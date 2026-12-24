<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Model\Delivery;

use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Fields\DatetimeField;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\JsonField;
use Bitrix\Main\ORM\Fields\StringField;

/**
 * Class ExecutorEffectTable
 *
 * DO NOT WRITE ANYTHING BELOW THIS
 *
 * <<< ORMENTITYANNOTATION
 * @method static EO_ExecutorEffect_Query query()
 * @method static EO_ExecutorEffect_Result getByPrimary($primary, array $parameters = [])
 * @method static EO_ExecutorEffect_Result getById($id)
 * @method static EO_ExecutorEffect_Result getList(array $parameters = [])
 * @method static EO_ExecutorEffect_Entity getEntity()
 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorEffect createObject($setDefaultValues = true)
 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorEffect_Collection createCollection()
 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorEffect wakeUpObject($row)
 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorEffect_Collection wakeUpCollection($rows)
 */
final class ExecutorEffectTable extends DataManager
{
	public static function getTableName(): string
	{
		return 'b_stafftrack_delivery_exec_effect';
	}

	public static function getMap(): array
	{
		return [
			(new IntegerField('ID'))
				->configurePrimary(true)
				->configureAutocomplete(true)
			,
			(new StringField('EFFECT_TYPE'))
				->configureSize(32)
				->configureRequired(true)
			,
			(new StringField('OPERATION_ID'))
				->configureSize(128)
				->configureRequired(true)
			,
			(new DatetimeField('DUE_AT'))
				->configureRequired(true)
			,
			(new IntegerField('ATTEMPTS'))
				->configureRequired(true)
				->configureDefaultValue(0)
			,
			(new DatetimeField('LEASE_UNTIL'))
				->configureNullable()
			,
			(new StringField('LEASE_TOKEN'))
				->configureSize(32)
				->configureNullable()
			,
			(new StringField('TERMINAL_STATE'))
				->configureSize(16)
				->configureNullable()
			,
			(new JsonField('CHAT_SELECTION'))
				->configureNullable()
			,
		];
	}
}
