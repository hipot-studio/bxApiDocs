<?php

namespace Bitrix\StaffTrack\Internal\Model;

use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Data\Internal\DeleteByFilterTrait;
use Bitrix\Main\ORM\Fields\BooleanField;
use Bitrix\Main\ORM\Fields\CryptoField;
use Bitrix\Main\ORM\Fields\DatetimeField;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\StringField;
use Bitrix\Main\ORM\Fields\JsonField;
use Bitrix\Main\Type\DateTime;
use Bitrix\StaffTrack\Internal\Entity\CheckInSource;

/**
 * Class CheckInTable
 *
 * <<< ORMENTITYANNOTATION
 * @method static EO_CheckIn_Query query()
 * @method static EO_CheckIn_Result getByPrimary($primary, array $parameters = [])
 * @method static EO_CheckIn_Result getById($id)
 * @method static EO_CheckIn_Result getList(array $parameters = [])
 * @method static EO_CheckIn_Entity getEntity()
 * @method static \Bitrix\StaffTrack\Internal\Model\CheckIn createObject($setDefaultValues = true)
 * @method static \Bitrix\StaffTrack\Internal\Model\CheckInCollection createCollection()
 * @method static \Bitrix\StaffTrack\Internal\Model\CheckIn wakeUpObject($row)
 * @method static \Bitrix\StaffTrack\Internal\Model\CheckInCollection wakeUpCollection($rows)
 */
class CheckInTable extends DataManager
{
	use DeleteByFilterTrait;

	public static function getTableName()
	{
		return 'b_stafftrack_check_in';
	}

	public static function getObjectClass(): string
	{
		return CheckIn::class;
	}

	public static function getCollectionClass(): string
	{
		return CheckInCollection::class;
	}

	public static function getMap(): array
	{
		return [
			(new IntegerField('ID'))
				->configurePrimary(true)
				->configureAutocomplete(true)
			,
			(new IntegerField('USER_ID'))
				->configureRequired(true)
			,
			(new DatetimeField('DATE_CREATE'))
				->configureDefaultValue(static fn() => new DateTime())
			,
			(new IntegerField('ENTITY_TYPE'))
				->configureRequired(true)
			,
			(new CryptoField('LATITUDE', ['crypto_enabled' => CryptoField::cryptoAvailable()]))
				->configureNullable()
			,
			(new CryptoField('LONGITUDE', ['crypto_enabled' => CryptoField::cryptoAvailable()]))
				->configureNullable()
			,
			(new StringField('DESCRIPTION'))
				->configureSize(255)
				->configureNullable()
			,
			(new CryptoField('ADDRESS', ['crypto_enabled' => CryptoField::cryptoAvailable()]))
				->configureNullable()
			,
			(new JsonField('MESSAGE_IDS'))
				->configureNullable()
				->configureDefaultValue('')
			,
			(new IntegerField('USER_TIMEZONE'))
				->configureNullable(true)
			,
			(new JsonField('FILE_IDS'))
				->configureNullable()
				->configureDefaultValue('')
			,
			(new IntegerField('SOURCE'))
				->configureDefaultValue(CheckInSource::MOBILE->value)
			,
			(new BooleanField('DIVERGENT'))
				->configureValues(0, 1)
				->configureDefaultValue(0)
			,
			(new CryptoField('OFFICE_ID', ['crypto_enabled' => CryptoField::cryptoAvailable()]))
				->configureNullable()
				->addFetchDataModifier(static fn ($value): ?int => $value === null || $value === '' ? null : (int)$value)
			,
		];
	}

	/**
	 * @param int[] $ids
	 */
	public static function deleteByIds(array $ids): void
	{
		$ids = array_filter(array_map('intval', $ids));

		if (empty($ids))
		{
			return;
		}

		static::deleteByFilter(['@ID' => $ids]);
	}
}
