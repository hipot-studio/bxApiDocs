<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Model;

use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Fields\DatetimeField;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\StringField;

class MessageVoteSyncTable extends DataManager
{
	public static function getTableName(): string
	{
		return 'b_aiassistant_message_vote_sync';
	}

	public static function getMap(): array
	{
		return [
			(new IntegerField('MESSAGE_ID'))->configurePrimary()->configureRequired(),
			(new IntegerField('USER_ID'))->configurePrimary()->configureRequired(),
			(new IntegerField('GENERATION'))->configureRequired(),
			(new IntegerField('ACK_GENERATION'))->configureRequired(),
			new StringField('DESIRED_VALUE'),
			new StringField('TRACE_ID'),
			new StringField('PORTAL_BASE_URL'),
			new DatetimeField('SCORE_TIMESTAMP'),
			new DatetimeField('WRITE_REQUESTED_AT'),
			new DatetimeField('WRITE_SCORE_TIMESTAMP'),
			new DatetimeField('DELETE_REQUESTED_AT'),
			(new StringField('SYNC_STATUS'))->configureRequired(),
			(new IntegerField('ATTEMPT_COUNT'))->configureRequired(),
			(new DatetimeField('FIRST_PENDING_AT'))->configureRequired(),
			new DatetimeField('NEXT_ATTEMPT_AT'),
			new DatetimeField('LEASE_UNTIL'),
			new StringField('LAST_ERROR_CODE'),
		];
	}
}
