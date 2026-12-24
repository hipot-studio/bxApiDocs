<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Request\Service\Authentication;

use Bitrix\AiAssistant\Request\Dto\AuthenticatedUserDto;

/**
 * Outcome of a successful authentication. `tokenId` is filled by the box branch - the tool-call
 * rate limit is keyed by it; the cloud branch has no such id and leaves it null.
 *
 * `accessSnapshot` carries the same distinction and must not be flattened: null means the branch
 * has no box connection behind it at all (cloud), while an empty array is a valid box connection
 * that grants nothing. Both end up denying every tool, but only the box case is a snapshot.
 */
final class AuthenticationResultDto
{
	/** @param array<string, array<int, string>>|null $accessSnapshot group code -> tool set ids */
	public function __construct(
		public readonly AuthenticatedUserDto $user,
		public readonly ?int $tokenId = null,
		public readonly ?array $accessSnapshot = null,
	)
	{
	}
}
