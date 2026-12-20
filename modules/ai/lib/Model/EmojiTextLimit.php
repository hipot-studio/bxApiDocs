<?php

declare(strict_types=1);

namespace Bitrix\AI\Model;

/**
 * Capacity of a text column for the value as it is written to the database.
 */
enum EmojiTextLimit
{
	/** TEXT: 65 535 bytes. */
	case Text;
	/** VARCHAR(255): 255 characters in utf8mb3 and utf8mb4 alike. */
	case Varchar255;

	public function fits(string $stored): bool
	{
		return match ($this)
		{
			self::Text => strlen($stored) <= 65535,
			self::Varchar255 => mb_strlen($stored, 'UTF-8') <= 255,
		};
	}
}
