<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Model;

use Bitrix\AiAssistant\Core\Enum\MessageVoteValue;
use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Data\Internal\DeleteByFilterTrait;
use Bitrix\Main\ORM\Fields\BooleanField;
use Bitrix\Main\ORM\Fields\DatetimeField;
use Bitrix\Main\ORM\Fields\EnumField;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\StringField;

class MessageVoteTable extends DataManager
{
	use DeleteByFilterTrait;

	public static function getTableName(): string
	{
		return 'b_aiassistant_message_vote';
	}

	public static function getMap(): array
	{
		return [
			(new IntegerField('MESSAGE_ID'))
				->configurePrimary()
				->configureRequired(),
			(new IntegerField('USER_ID'))
				->configurePrimary()
				->configureRequired(),
			(new IntegerField('CHAT_ID'))
				->configureRequired(),
			(new IntegerField('BOT_ID'))
				->configureRequired(),
			(new StringField('BOT_CODE'))
				->configureSize(50),
			(new EnumField('VALUE'))
				->configureRequired()
				->configureValues(MessageVoteValue::getAll()),
			(new DatetimeField('CREATED_AT'))
				->configureRequired(),
			(new DatetimeField('UPDATED_AT'))
				->configureRequired(),
			new StringField('TRACE_ID'),
			new StringField('PORTAL_BASE_URL'),
			new DatetimeField('SCORE_TIMESTAMP'),
			(new BooleanField('SYNC_REQUIRED'))
				->configureValues('N', 'Y')
				->configureDefaultValue('N'),
		];
	}
}
