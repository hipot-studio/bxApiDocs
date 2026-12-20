<?php

namespace Bitrix\Mail\Internals;

use Bitrix\Mail\Internal\Service\Avatar\Resource\AvatarResourceStorage;
use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Fields\DatetimeField;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\StringField;

class MailboxAvatarResourceTable extends DataManager
{
	public const STATE_PENDING = AvatarResourceStorage::STATE_PENDING;
	public const STATE_ATTACHED = AvatarResourceStorage::STATE_ATTACHED;
	public const STATE_ORPHANED = AvatarResourceStorage::STATE_ORPHANED;
	public const STATE_DELETING = AvatarResourceStorage::STATE_DELETING;

	public const SOURCE_MANUAL = 'manual';
	public const SOURCE_PROVIDER = 'provider';

	public static function getTableName(): string
	{
		return 'b_mail_mailbox_avatar_resource';
	}

	public static function getMap(): array
	{
		return [
			(new IntegerField('ID'))
				->configurePrimary()
				->configureAutocomplete()
			,
			(new IntegerField('MAILBOX_ID'))
				->configureRequired()
			,
			(new IntegerField('FILE_ID'))
				->configureRequired()
			,
			(new IntegerField('CREATED_BY'))
				->configureRequired()
			,
			(new StringField('STATE'))
				->configureRequired()
				->configureSize(16)
				->configureDefaultValue(self::STATE_PENDING)
			,
			(new DatetimeField('CREATED_AT'))
				->configureRequired()
				->configureDefaultValueNow()
			,
			// Place in the cleanup queue: the last attempt, or the creation while there was none.
			(new DatetimeField('LAST_ATTEMPT_AT'))
				->configureRequired()
				->configureDefaultValueNow()
			,
			(new StringField('SOURCE'))
				->configureRequired()
				->configureSize(16)
				->configureDefaultValue(self::SOURCE_MANUAL)
			,
			// Origin of an imported picture: empty for everything uploaded by hand.
			(new StringField('SOURCE_ACCOUNT'))
				->configureSize(255)
				->configureNullable()
			,
			(new StringField('SOURCE_URL'))
				->configureSize(1000)
				->configureNullable()
			,
			(new StringField('SOURCE_DIGEST'))
				->configureSize(64)
				->configureNullable()
			,
			(new DatetimeField('SOURCE_CHECKED_AT'))
				->configureNullable()
			,
		];
	}
}
