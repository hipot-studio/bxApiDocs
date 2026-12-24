<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\McpToken\Dto;

use Bitrix\Main\Type\DateTime;

/**
 * Result of a token issue. `token` is the only place the full token value ever exists:
 * it is not stored, logged or recoverable - the caller shows it once and forgets it.
 */
final class IssuedTokenDto
{
	public function __construct(
		public readonly int $id,
		public readonly int $userId,
		public readonly string $title,
		public readonly string $token,
		public readonly DateTime $dateCreate,
		public readonly ?DateTime $expiresAt,
	)
	{
	}
}
