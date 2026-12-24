<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Model;

use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Data\Internal\DeleteByFilterTrait;
use Bitrix\Main\ORM\Fields\DatetimeField;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\Relations\Reference;
use Bitrix\Main\ORM\Fields\StringField;
use Bitrix\Main\ORM\Fields\TextField;
use Bitrix\Main\ORM\Query\Join;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\UserTable;

/**
 * Local MCP tokens of a box installation: selector is public, only the SHA-256 fingerprint
 * of the secret is stored. Token status is derived, never persisted.
 */
class McpTokenTable extends DataManager
{
	use DeleteByFilterTrait;

	public static function getTableName(): string
	{
		return 'b_aiassistant_mcp_token';
	}

	public static function getMap(): array
	{
		return [
			(new IntegerField('ID'))
				->configurePrimary()
				->configureAutocomplete(),
			(new IntegerField('USER_ID'))
				->configureRequired(),
			(new Reference(
				'USER',
				UserTable::class,
				Join::on('this.USER_ID', 'ref.ID'),
			)),
			(new StringField('TITLE'))
				->configureSize(255)
				->configureRequired(),
			(new StringField('SELECTOR'))
				->configureSize(32)
				->configureRequired(),
			(new StringField('SECRET_HASH'))
				->configureSize(64)
				->configureNullable(),
			(new DatetimeField('DATE_CREATE'))
				->configureRequired()
				->configureDefaultValue(static function () {
					return new DateTime();
				}),
			(new DatetimeField('EXPIRES_AT'))
				->configureNullable(),
			(new DatetimeField('REVOKED_AT'))
				->configureNullable(),
			(new DatetimeField('LAST_USED_AT'))
				->configureNullable(),
			// No configureSize(): a size truncates the value silently instead of validating it.
			(new TextField('ACCESS_SNAPSHOT'))
				->configureNullable(),
		];
	}
}
