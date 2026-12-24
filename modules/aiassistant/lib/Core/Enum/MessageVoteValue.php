<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Enum;

enum MessageVoteValue: string
{
	case Like = 'like';
	case Dislike = 'dislike';

	public static function getAll(): array
	{
		return array_map(static fn(self $case): string => $case->value, self::cases());
	}
}
