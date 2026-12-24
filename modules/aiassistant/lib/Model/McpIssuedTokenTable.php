<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Model;

use Bitrix\AiAssistant\Entity\McpIssuedToken;
use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Data\Internal\DeleteByFilterTrait;
use Bitrix\Main\ORM\Fields\DatetimeField;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\StringField;
use Bitrix\Main\Type\DateTime;

class McpIssuedTokenTable extends DataManager
{
	use DeleteByFilterTrait;

	public static function getTableName(): string
	{
		return 'b_aiassistant_mcp_issued_token';
	}

	public static function getMap(): array
	{
		return [
			(new IntegerField('ID'))
				->configurePrimary()
				->configureAutocomplete(),
			(new IntegerField('USER_ID'))
				->configureRequired(),
			(new StringField('TYPE'))
				->configureSize(1)
				->configureRequired()
				->configureDefaultValue(McpIssuedToken::TYPE_USER),
			(new StringField('TITLE'))
				->configureSize(255)
				->configureRequired(),
			(new StringField('SCOPES'))
				->configureSize(500),
			(new IntegerField('PUID'))
				->configureRequired(),
			(new IntegerField('IAT'))
				->configureRequired(),
			(new DatetimeField('EXPIRES_AT'))
				->configureRequired(),
			(new DatetimeField('CREATED_AT'))
				->configureRequired()
				->configureDefaultValue(static function () {
					return new DateTime();
				}),
			// Empty until the token is used: records issued before the accounting have no history.
			new DatetimeField('LAST_ACTIVITY_AT'),
		];
	}
}
