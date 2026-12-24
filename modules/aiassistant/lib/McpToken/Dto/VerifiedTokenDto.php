<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\McpToken\Dto;

/**
 * Successful verification of a bearer token. Carries no secret material: `tokenId` is the
 * non-secret row id, used as the key of the tool-call rate limit.
 *
 * `accessSnapshot` is the access granted at issue time, group code -> tool set ids. An empty array
 * means no access at all: a token issued before the snapshot existed, or one that could not be read.
 */
final class VerifiedTokenDto
{
	/** @param array<string, array<int, string>> $accessSnapshot */
	public function __construct(
		public readonly int $userId,
		public readonly int $tokenId,
		public readonly array $accessSnapshot = [],
	)
	{
	}
}
