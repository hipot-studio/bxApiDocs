<?php

namespace Bitrix\AiAssistant\RemoteMcp\Model;

use Bitrix\AiAssistant\RemoteMcp\Enum\McpAuthType;
use Bitrix\AiAssistant\RemoteMcp\Enum\McpSourceType;
use Bitrix\AiAssistant\RemoteMcp\Enum\McpTransportType;
use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Event;
use Bitrix\Main\ORM\EventResult;
use Bitrix\Main\ORM\Fields\ArrayField;
use Bitrix\Main\ORM\Fields\BooleanField;
use Bitrix\Main\ORM\Fields\DatetimeField;
use Bitrix\Main\ORM\Fields\EnumField;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\StringField;
use Bitrix\Main\ORM\Fields\TextField;
use Bitrix\Main\Type\DateTime;

/**
 * Class McpServerTable
 *
 * DO NOT WRITE ANYTHING BELOW THIS
 *
 * <<< ORMENTITYANNOTATION
 * @method static EO_McpServer_Query query()
 * @method static EO_McpServer_Result getByPrimary($primary, array $parameters = [])
 * @method static EO_McpServer_Result getById($id)
 * @method static EO_McpServer_Result getList(array $parameters = [])
 * @method static EO_McpServer_Entity getEntity()
 * @method static \Bitrix\AiAssistant\RemoteMcp\Model\EO_McpServer createObject($setDefaultValues = true)
 * @method static \Bitrix\AiAssistant\RemoteMcp\Model\EO_McpServer_Collection createCollection()
 * @method static \Bitrix\AiAssistant\RemoteMcp\Model\EO_McpServer wakeUpObject($row)
 * @method static \Bitrix\AiAssistant\RemoteMcp\Model\EO_McpServer_Collection wakeUpCollection($rows)
 */
class McpServerTable extends DataManager
{
	public static function getTableName(): string
	{
		return 'b_aiassistant_remote_mcp_server';
	}

	public static function getMap(): array
	{
		return [
			(new IntegerField('ID'))
				->configurePrimary()
				->configureAutocomplete(),
			(new StringField('NAME'))
				->configureRequired()
				->configureSize(255),
			(new TextField('DESCRIPTION')),
			(new StringField('SERVER_URL'))
				->configureRequired()
				->configureSize(500),
			(new EnumField('TRANSPORT_TYPE'))
				->configureRequired()
				->configureValues(McpTransportType::getAll())
				->configureDefaultValue(McpTransportType::Http->value),
			(new EnumField('AUTH_TYPE'))
				->configureRequired()
				->configureValues(McpAuthType::getAll())
				->configureDefaultValue(McpAuthType::Open->value),
			(new ArrayField('CAPABILITIES'))
				->configureSerializationJson(),
			(new StringField('INTERNAL_CODE'))
				->configureSize(50)
				->configureNullable(),
			(new BooleanField('IS_ACTIVE'))
				->configureDefaultValue(true),
			(new EnumField('SOURCE_TYPE'))
				->configureRequired()
				->configureValues(McpSourceType::getAll())
				->configureDefaultValue(McpSourceType::Common->value),
			(new StringField('PROVIDER'))
				->configureSize(255),
			(new StringField('ICON_URL'))
				->configureSize(500),
			(new IntegerField('MARKET_APP_ID')),
			(new IntegerField('CREATED_BY'))
				->configureRequired(),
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
