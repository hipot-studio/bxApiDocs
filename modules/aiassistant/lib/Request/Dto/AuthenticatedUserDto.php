<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Request\Dto;

final class AuthenticatedUserDto
{
	public function __construct(
		public readonly int $id = 0,
		/** Tool sets the token was issued for (JWT claim `mcp`); null when the token carries no claim. */
		public readonly ?string $mcpClaim = null,
	)
	{
	}
}
