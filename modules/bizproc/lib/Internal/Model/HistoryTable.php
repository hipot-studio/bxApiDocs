<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Model;

use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Data\Internal\DeleteByFilterTrait;
use Bitrix\Main\ORM\Fields\DatetimeField;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\StringField;
use Bitrix\Main\Type\DateTime;

/**
 * Document history: saved versions of documents.
 *
 * Fields:
 * <ul>
 * <li> ID int mandatory
 * <li> MODULE_ID string(32) optional
 * <li> ENTITY string(64) mandatory
 * <li> DOCUMENT_ID string(128) mandatory
 * <li> NAME string(255) mandatory
 * <li> DOCUMENT blob optional, serialized by the history service
 * <li> MODIFIED datetime mandatory default current datetime
 * <li> USER_ID int optional
 * </ul>
 *
 * DO NOT WRITE ANYTHING BELOW THIS
 *
 * <<< ORMENTITYANNOTATION
 * @method static EO_History_Query query()
 * @method static EO_History_Result getByPrimary($primary, array $parameters = [])
 * @method static EO_History_Result getById($id)
 * @method static EO_History_Result getList(array $parameters = [])
 * @method static EO_History_Entity getEntity()
 * @method static \Bitrix\Bizproc\Internal\Model\EO_History createObject($setDefaultValues = true)
 * @method static \Bitrix\Bizproc\Internal\Model\EO_History_Collection createCollection()
 * @method static \Bitrix\Bizproc\Internal\Model\EO_History wakeUpObject($row)
 * @method static \Bitrix\Bizproc\Internal\Model\EO_History_Collection wakeUpCollection($rows)
 */
final class HistoryTable extends DataManager
{
	use DeleteByFilterTrait;

	public static function getTableName(): string
	{
		return 'b_bp_history';
	}

	public static function getMap(): array
	{
		return [
			(new IntegerField('ID'))
				->configurePrimary()
				->configureAutocomplete()
			,
			(new StringField('MODULE_ID'))
				->configureSize(32)
				->configureNullable()
			,
			(new StringField('ENTITY'))
				->configureSize(64)
				->configureRequired()
			,
			(new StringField('DOCUMENT_ID'))
				->configureSize(128)
				->configureRequired()
			,
			(new StringField('NAME'))
				->configureSize(255)
				->configureRequired()
			,
			(new StringField('DOCUMENT'))
				->configureBinary()
				->configureNullable()
			,
			(new DatetimeField('MODIFIED'))
				->configureDefaultValue(static fn() => new DateTime())
			,
			(new IntegerField('USER_ID'))
				->configureNullable()
			,
		];
	}
}
