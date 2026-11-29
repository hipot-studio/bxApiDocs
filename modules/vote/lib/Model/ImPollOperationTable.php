<?php

declare(strict_types=1);

namespace Bitrix\Vote\Model;

use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Fields\DatetimeField;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\StringField;
use Bitrix\Main\Type\DateTime;

final class ImPollOperationTable extends DataManager
{
	public const DELIVERY_PENDING = 'pending';
	public const DELIVERY_CLAIMED = 'claimed';
	public const DELIVERY_SENT = 'sent';
	public const DELIVERY_CANCELLED = 'cancelled';

	public static function getTableName(): string
	{
		return 'b_vote_im_operation';
	}

	public static function getMap(): array
	{
		return [
			(new IntegerField('VOTE_ID'))->configurePrimary(),
			(new StringField('OPERATION_ID'))->configurePrimary()->configureSize(36),
			(new IntegerField('ACTOR_ID'))->configureRequired(),
			(new StringField('ACTION'))->configureRequired()->configureSize(16),
			(new IntegerField('EXPECTED_CYCLE'))->configureRequired(),
			(new IntegerField('RESULT_CYCLE'))->configureRequired(),
			(new IntegerField('RESULT_REVISION'))->configureRequired(),
			(new StringField('REQUEST_HASH'))->configureRequired()->configureSize(64),
			(new DatetimeField('DEADLINE'))->configureNullable(),
			(new StringField('DELIVERY_STATUS'))->configureSize(16)->configureDefaultValue(self::DELIVERY_PENDING),
			(new DatetimeField('NEXT_ATTEMPT'))->configureNullable(),
			(new StringField('CLAIM_TOKEN'))->configureSize(36)->configureNullable(),
			(new DatetimeField('CLAIM_UNTIL'))->configureNullable(),
			(new IntegerField('ATTEMPTS'))->configureDefaultValue(0),
			(new IntegerField('IM_MESSAGE_ID'))->configureNullable(),
			(new DatetimeField('CREATED_AT'))->configureDefaultValue(static fn() => new DateTime()),
		];
	}
}
