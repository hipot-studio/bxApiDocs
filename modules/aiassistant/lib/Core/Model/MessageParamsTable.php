<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Model;

use Bitrix\AiAssistant\Core\Enum\MessageType;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\Entity\DataManager;
use Bitrix\Main\Entity\IntegerField;
use Bitrix\Main\ORM\Data\Internal\DeleteByFilterTrait;
use Bitrix\Main\ORM\Fields\ArrayField;
use Bitrix\Main\ORM\Fields\DatetimeField;
use Bitrix\Main\ORM\Fields\EnumField;
use Bitrix\Main\SystemException;

/**
 * Class MessageParamsTable
 *
 * DO NOT WRITE ANYTHING BELOW THIS
 *
 * <<< ORMENTITYANNOTATION
 * @method static EO_MessageParams_Query query()
 * @method static EO_MessageParams_Result getByPrimary($primary, array $parameters = [])
 * @method static EO_MessageParams_Result getById($id)
 * @method static EO_MessageParams_Result getList(array $parameters = [])
 * @method static EO_MessageParams_Entity getEntity()
 * @method static \Bitrix\AiAssistant\Core\Model\MessageParams createObject($setDefaultValues = true)
 * @method static \Bitrix\AiAssistant\Core\Model\MessagesParams createCollection()
 * @method static \Bitrix\AiAssistant\Core\Model\MessageParams wakeUpObject($row)
 * @method static \Bitrix\AiAssistant\Core\Model\MessagesParams wakeUpCollection($rows)
 */
class MessageParamsTable extends DataManager
{
	use DeleteByFilterTrait;

	public static function getTableName(): string
	{
		return 'b_aiassistant_message_params';
	}

	public static function getObjectClass(): string
	{
		return MessageParams::class;
	}

	public static function getCollectionClass()
	{
		return MessagesParams::class;
	}

	/**
	 * @throws SystemException
	 * @throws ArgumentException
	 */
	public static function getMap(): array
	{
		return [
			(new IntegerField('ID'))
				->configurePrimary(),
			(new IntegerField('CHAT_ID'))
				->configureRequired(),
			(new EnumField('TYPE'))
				->configureDefaultValue(MessageType::Default->value)
				->configureValues(array_column(MessageType::cases(), 'value'))
				->configureRequired(),
			(new ArrayField('PARAMS'))
				->configureDefaultValue('')
				->configureSerializationJson(),
			(new DatetimeField('DATE_CREATE')),
		];
	}
}