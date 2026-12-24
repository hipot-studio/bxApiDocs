<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Request\Service\Authentication;

use Bitrix\AiAssistant\McpToken\Service\TokenService;
use Bitrix\AiAssistant\Request\Dto\AuthenticatedUserDto;

/**
 * Box branch: an opaque local token verified by TokenService. The validator knows
 * nothing about transports - HTTP codes are the adapters' business - and never logs the bearer.
 */
class McpTokenAuthenticator implements UserAuthenticatorInterface
{
	public function __construct(
		private readonly TokenService $tokenService = new TokenService(),
	)
	{
	}

	public function authenticate(string $bearer): AuthenticationResultDto
	{
		$verified = $this->tokenService->verify($bearer);

		if ($verified === null)
		{
			throw new NotAuthenticatedException('Unauthenticated');
		}

		// The snapshot is already parsed by TokenService; it is carried further as is, empty array
		// included - that is zero access, not a missing value.
		return new AuthenticationResultDto(
			new AuthenticatedUserDto($verified->userId),
			$verified->tokenId,
			$verified->accessSnapshot,
		);
	}
}
