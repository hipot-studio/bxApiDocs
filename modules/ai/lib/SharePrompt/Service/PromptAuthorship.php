<?php

declare(strict_types=1);

namespace Bitrix\AI\SharePrompt\Service;

/**
 * The single rule of who may change a shared prompt: its text, recipients and activity for everyone.
 */
final class PromptAuthorship
{
	/**
	 * A prompt without an author stays open to its recipients: the first editor becomes its author.
	 */
	public static function canChange(int $authorId, int $userId): bool
	{
		return $userId > 0 && ($authorId === 0 || $authorId === $userId);
	}
}
