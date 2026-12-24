<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\RemoteMcp\Model;

use Bitrix\AiAssistant\RemoteMcp\Enum\SharingEntityType;
use Bitrix\Main\ORM\Data\Internal\DeleteByFilterTrait;
use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Event;
use Bitrix\Main\ORM\EventResult;
use Bitrix\Main\ORM\Fields\DatetimeField;
use Bitrix\Main\ORM\Fields\EnumField;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\Relations\Reference;
use Bitrix\Main\ORM\Query\Join;
use Bitrix\Main\Type\DateTime;

/**
 * Class McpAuthSharingTable
 *
 * DO NOT WRITE ANYTHING BELOW THIS
 *
 * <<< ORMENTITYANNOTATION
 * @method static EO_McpAuthSharing_Query query()
 * @method static EO_McpAuthSharing_Result getByPrimary($primary, array $parameters = [])
 * @method static EO_McpAuthSharing_Result getById($id)
 * @method static EO_McpAuthSharing_Result getList(array $parameters = [])
 * @method static EO_McpAuthSharing_Entity getEntity()
 * @method static \Bitrix\AiAssistant\RemoteMcp\Model\EO_McpAuthSharing createObject($setDefaultValues = true)
 * @method static \Bitrix\AiAssistant\RemoteMcp\Model\EO_McpAuthSharing_Collection createCollection()
 * @method static \Bitrix\AiAssistant\RemoteMcp\Model\EO_McpAuthSharing wakeUpObject($row)
 * @method static \Bitrix\AiAssistant\RemoteMcp\Model\EO_McpAuthSharing_Collection wakeUpCollection($rows)
 */
class McpAuthSharingTable extends DataManager
{
	use DeleteByFilterTrait;

	public static function getTableName(): string
	{
		return 'b_aiassistant_remote_mcp_auth_sharing';
	}

	public static function getMap(): array
	{
		return [
			(new IntegerField('ID'))
				->configurePrimary()
				->configureAutocomplete(),
			(new IntegerField('OWNER_USER_AUTH_ID'))
				->configureRequired(),
			(new EnumField('ENTITY_TYPE'))
				->configureRequired()
				->configureValues(SharingEntityType::getAll()),
			(new IntegerField('ENTITY_ID')),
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

			(new Reference(
				'OWNER_AUTH',
				McpUserAuthTable::class,
				Join::on('this.OWNER_USER_AUTH_ID', 'ref.ID')
			))->configureJoinType(Join::TYPE_INNER),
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
