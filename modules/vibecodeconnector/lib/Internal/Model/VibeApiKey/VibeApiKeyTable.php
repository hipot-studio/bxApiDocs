<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Model\VibeApiKey;

use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Data\Internal\DeleteByFilterTrait;
use Bitrix\Main\ORM\Fields\CryptoField;
use Bitrix\Main\ORM\Fields\DatetimeField;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\StringField;

final class VibeApiKeyTable extends DataManager
{
	use DeleteByFilterTrait;

	public static function getTableName(): string
	{
		return 'b_vibecodeconnector_vibe_api_key';
	}

	public static function getMap(): array
	{
		return [
			(new IntegerField('ID'))
				->configurePrimary()
				->configureAutocomplete(),

			(new IntegerField('USER_ID'))
				->configureRequired(),

			(new StringField('CONSUMER'))
				->configureRequired()
				->configureSize(50),

			(new CryptoField('API_KEY', ['crypto_enabled' => CryptoField::cryptoAvailable()]))
				->configureRequired(),

			(new StringField('API_BASE_URL'))
				->configureRequired()
				->configureSize(255),

			(new DatetimeField('EXPIRES_AT'))
				->configureRequired(),
		];
	}
}
