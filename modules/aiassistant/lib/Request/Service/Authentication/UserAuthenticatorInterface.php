<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Request\Service\Authentication;

use Bitrix\AiAssistant\Exceptions\InvalidArgumentException;

/**
 * One bearer credential in, one authenticated user out. Which implementation answers is pinned by
 * the entry point - the box MCP endpoint takes McpTokenAuthenticator, the legacy cloud route takes
 * JwtUserAuthenticator - there is no fallback chain between the cloud and the box validators.
 */
interface UserAuthenticatorInterface
{
	/**
	 * @throws InvalidArgumentException when the credential does not authenticate anybody
	 */
	public function authenticate(string $bearer): AuthenticationResultDto;
}
