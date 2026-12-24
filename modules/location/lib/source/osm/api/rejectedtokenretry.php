<?php

namespace Bitrix\Location\Source\Osm\Api;

use Bitrix\Location\Source\Osm\Token;

/**
 * Repeats a gateway request once with a new token after the gateway has rejected the current one.
 * @internal
 */
final class RejectedTokenRetry
{
	public const REJECT_STATUSES = [401, 403];

	private \Closure $refresh;

	/**
	 * @param \Closure $refresh Returns a token to replace the rejected one, or null: fn(string $rejected): ?Token.
	 */
	public function __construct(\Closure $refresh)
	{
		$this->refresh = $refresh;
	}

	/**
	 * Sends the request and, if the token is rejected and a new one is available, sends it once more.
	 *
	 * @param string $token
	 * @param \Closure $send Sends the request with the token: fn(string $token): array{0: int, 1: string|false}.
	 * @return array{0: int, 1: string|false} Status and body of the final response.
	 */
	public function run(string $token, \Closure $send): array
	{
		$response = $send($token);

		if ($token === '' || !in_array((int)$response[0], self::REJECT_STATUSES, true))
		{
			return $response;
		}

		/** @var Token|null $newToken */
		$newToken = ($this->refresh)($token);
		if (
			!$newToken
			|| $newToken->getToken() === ''
			|| $newToken->getToken() === $token
		)
		{
			return $response;
		}

		return $send($newToken->getToken());
	}
}
