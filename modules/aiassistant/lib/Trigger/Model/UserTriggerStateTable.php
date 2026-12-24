<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Trigger\Model;

use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Data\Internal\MergeTrait;
use Bitrix\Main\ORM\Fields\BooleanField;
use Bitrix\Main\ORM\Fields\DatetimeField;
use Bitrix\Main\ORM\Fields\IntegerField;

final class UserTriggerStateTable extends DataManager
{
	use MergeTrait;

	public static function getTableName(): string
	{
		return 'b_aiassistant_trigger_user_state';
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
			(new BooleanField('CLOSED_BY_USER'))
				->configureValues('N', 'Y')
				->configureDefaultValue('N'),
			(new DatetimeField('UPDATED_AT'))
				->configureRequired(true),
		];
	}
}
