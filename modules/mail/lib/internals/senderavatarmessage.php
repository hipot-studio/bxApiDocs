<?php

declare(strict_types=1);

namespace Bitrix\Mail\Internals;

use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Fields\DatetimeField;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\StringField;

/**
 * Index of the incoming message that grounds a shared sender avatar of an address within a mailbox.
 * MESSAGE_ID 0 means no grounding message is known; the scan fields keep the progress of the mailbox walk.
 * DATE_REQUEST is when the pair was last asked for, DATE_CHECK when a pass over the whole mailbox last ended
 * (or a known grounding message was remembered): an incremental check above SCANNED_TO_ID leaves it as it is.
 */
final class SenderAvatarMessageTable extends DataManager
{
	public const STATE_PENDING = 'pending';
	public const STATE_READY = 'ready';

	public static function getTableName(): string
	{
		return 'b_mail_sender_avatar_message';
	}

	public static function getMap(): array
	{
		return [
			(new IntegerField('ID'))
				->configurePrimary()
				->configureAutocomplete()
			,
			(new StringField('EMAIL_NORMALIZED'))
				->configureRequired()
				->configureSize(255)
			,
			(new IntegerField('MAILBOX_ID'))
				->configureRequired()
			,
			(new IntegerField('MESSAGE_ID'))
				->configureRequired()
				->configureDefaultValue(0)
			,
			(new StringField('STATE'))
				->configureRequired()
				->configureSize(16)
				->configureDefaultValue(self::STATE_PENDING)
			,
			(new IntegerField('SCANNED_TO_ID'))
				->configureRequired()
				->configureDefaultValue(0)
			,
			(new IntegerField('SCAN_TOP'))
				->configureRequired()
				->configureDefaultValue(0)
			,
			(new IntegerField('SCAN_CURSOR'))
				->configureRequired()
				->configureDefaultValue(0)
			,
			(new DatetimeField('DATE_REQUEST'))
				->configureRequired()
				->configureDefaultValueNow()
			,
			new DatetimeField('DATE_CHECK'),
		];
	}
}
