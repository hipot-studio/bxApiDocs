<?php

namespace Bitrix\Sign\Internal\HandOut;

use Bitrix\Main\Entity;
use Bitrix\Main\ORM\Fields\ArrayField;
use Bitrix\Main\ORM\Fields\IntegerField;

/**
 * Class SourceTable
 *
 * DO NOT WRITE ANYTHING BELOW THIS
 *
 * <<< ORMENTITYANNOTATION
 * @method static EO_Source_Query query()
 * @method static EO_Source_Result getByPrimary($primary, array $parameters = [])
 * @method static EO_Source_Result getById($id)
 * @method static EO_Source_Result getList(array $parameters = [])
 * @method static EO_Source_Entity getEntity()
 * @method static \Bitrix\Sign\Internal\HandOut\EO_Source createObject($setDefaultValues = true)
 * @method static \Bitrix\Sign\Internal\HandOut\EO_Source_Collection createCollection()
 * @method static \Bitrix\Sign\Internal\HandOut\EO_Source wakeUpObject($row)
 * @method static \Bitrix\Sign\Internal\HandOut\EO_Source_Collection wakeUpCollection($rows)
 */
class SourceTable extends Entity\DataManager
{
	public static function getTableName(): string
	{
		return 'b_sign_hand_out_source';
	}

	public static function getMap(): array
	{
		return [
			(new IntegerField('ID'))
				->configurePrimary()
				->configureAutocomplete()
			,
			(new IntegerField('HAND_OUT_ID'))
				->configureRequired()
			,
			(new IntegerField('SOURCE_DOCUMENT_ID'))
				->configureRequired()
			,
			(new IntegerField('TEMPLATE_ID'))
				->configureNullable()
			,
			(new IntegerField('POSITION'))
				->configureRequired()
			,
			(new ArrayField('SNAPSHOT'))
				->configureRequired()
			,
			(new IntegerField('SERVICE_DOCUMENT_ID'))
				->configureNullable()
			,
		];
	}
}
