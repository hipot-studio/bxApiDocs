<?php

declare(strict_types=1);

namespace Bitrix\Disk\Document\Vibeoffice;

enum CopyReason: string
{
	case ChangedOutside = 'changed_outside';
	case StaleSession = 'stale_session';
	case TooLarge = 'too_large';
	case Format = 'format';
	case OriginalDeleted = 'original_deleted';
	case Undelivered = 'undelivered';

	public static function fromRefusal(string $reason): self
	{
		return match ($reason)
		{
			'file_too_large' => self::TooLarge,
			'format_restricted' => self::Format,
			'file_missing' => self::OriginalDeleted,
			default => self::Undelivered,
		};
	}
}
