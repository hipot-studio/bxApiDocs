<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Entity;

use Bitrix\Main\Type\DateTime;

/**
 * Metadata of an issued MCP token. The token value itself is never part of the registry:
 * the truth about validity lives in Network and in the JWT, and (puid, iat) is what ties
 * a record to the token the revocation service names.
 */
final class McpIssuedToken
{
	public const TYPE_USER = 'U';
	public const TYPE_BI = 'B';

	/**
	 * @param string[] $scopes Tool set scope codes (DTO-03)
	 */
	public function __construct(
		public readonly int $userId,
		public readonly string $title,
		public readonly array $scopes,
		public readonly int $puid,
		public readonly int $iat,
		public readonly DateTime $expiresAt,
		public readonly string $type = self::TYPE_USER,
		public readonly ?DateTime $createdAt = null,
		public readonly ?int $id = null,
		public readonly ?DateTime $lastActivityAt = null,
	)
	{
	}
}
