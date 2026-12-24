<?php

namespace Bitrix\AiAssistant\RemoteMcp\Model;

use Bitrix\AiAssistant\RemoteMcp\Enum\McpAuthType;
use Bitrix\AiAssistant\RemoteMcp\Enum\SharingOptionType;
use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Data\Internal\DeleteByFilterTrait;
use Bitrix\Main\ORM\Event;
use Bitrix\Main\ORM\EventResult;
use Bitrix\Main\ORM\Fields\BooleanField;
use Bitrix\Main\ORM\Fields\CryptoField;
use Bitrix\Main\ORM\Fields\DatetimeField;
use Bitrix\Main\ORM\Fields\EnumField;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\StringField;
use Bitrix\Main\Type\DateTime;

class McpUserAuthTable extends DataManager
{
	use DeleteByFilterTrait;

	public static function getTableName(): string
	{
		return 'b_aiassistant_remote_mcp_user_auth';
	}

	public static function getMap(): array
	{
		return [
			(new IntegerField('ID'))
				->configurePrimary()
				->configureAutocomplete(),
			(new IntegerField('USER_ID'))
				->configureRequired(),
			(new IntegerField('MCP_SERVER_ID'))
				->configureRequired(),
			(new StringField('NAME'))
				->configureRequired()
				->configureSize(255),
			(new EnumField('AUTH_TYPE'))
				->configureRequired()
				->configureValues(McpAuthType::getAll()),
			(new CryptoField('AUTH_DATA')),
			(new DatetimeField('EXPIRES_AT')),
			(new BooleanField('IS_ACTIVE'))
				->configureDefaultValue(true),
			(new DatetimeField('CREATED_AT'))
				->configureRequired()
				->configureDefaultValue(function () {
					return new DateTime();
				}),
			(new DatetimeField('UPDATED_AT'))
				->configureRequired()
				->configureDefaultValue(function () {
					return new DateTime();
				}),
			(new EnumField('SHARING_OPTION'))
				->configureValues(SharingOptionType::getAll())
				->configureDefaultValue(SharingOptionType::Self->value),
		];
	}

	public static function onBeforeUpdate(Event $event): EventResult
	{
		$result = new EventResult();
		$result->modifyFields([
			'UPDATED_AT' => new DateTime(),
		]);

		return $result;
	}
}
