<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Trigger\Model;

use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Data\Internal\DeleteByFilterTrait;
use Bitrix\Main\ORM\Data\Internal\MergeTrait;
use Bitrix\Main\ORM\Fields\DatetimeField;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\StringField;

final class ChatMapTable extends DataManager
{
	use DeleteByFilterTrait;
	use MergeTrait;

	public static function getTableName(): string
	{
		return 'b_aiassistant_trigger_chat_map';
	}

	public static function getMap(): array
	{
		return [
			(new IntegerField('ID'))
				->configurePrimary(true)
				->configureAutocomplete(true),
			(new IntegerField('USER_ID'))
				->configureRequired(true),
			(new IntegerField('TRIGGER_ID'))
				->configureRequired(true),
			(new StringField('ENTITY_ID'))
				->configureRequired(true)
				->configureSize(64),
			(new IntegerField('CHAT_ID'))
				->configureRequired(true),
			(new DatetimeField('UPDATED_AT'))
				->configureRequired(true),
		];
	}
}
