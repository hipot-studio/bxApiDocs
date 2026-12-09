<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Model\Catalog;

use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Data\Internal\DeleteByFilterTrait;
use Bitrix\Main\ORM\Fields\CryptoField;
use Bitrix\Main\ORM\Fields\DatetimeField;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\StringField;

final class ExternalTokenTable extends DataManager
{
	use DeleteByFilterTrait;

	public static function getTableName(): string
	{
		return 'b_vibecodeconnector_catalog_external_token';
	}

	public static function getMap(): array
	{
		return [
			(new IntegerField('ID'))
				->configurePrimary()
				->configureAutocomplete(),

			(new IntegerField('USER_ID'))
				->configureRequired(),

			(new IntegerField('CATALOG_ITEM_ID'))
				->configureRequired(),

			(new CryptoField('TOKEN', ['crypto_enabled' => CryptoField::cryptoAvailable()]))
				->configureRequired(),

			(new IntegerField('KEY_VERSION'))
				->configureRequired(),

			(new StringField('FINGERPRINT'))
				->configureRequired()
				->configureSize(64),

			(new StringField('LAST_CHARS'))
				->configureRequired()
				->configureSize(4),

			(new IntegerField('SAVED_BY'))
				->configureRequired(),

			(new DatetimeField('SAVED_AT'))
				->configureRequired(),
		];
	}
}
