<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Service;

use Bitrix\AiAssistant\Entity\McpIssuedToken;
use Bitrix\AiAssistant\Facade\TracedLogger;
use Bitrix\AiAssistant\Repository\McpIssuedTokenRepository;
use Bitrix\AiAssistant\Request\Service\RevocationService;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Engine\UrlManager;
use Bitrix\Main\Error;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Result;

Loc::loadMessages(__FILE__);

/**
 * Closing of an issued MCP connection. The local revocation is the result the caller gets: it is
 * what stops the token on this portal, while the external cleanup of the network is an attempt
 * after it and never turns a closed connection back into an open one.
 */
final class McpTokenRevokeService
{
	public const CONNECTION_NOT_AVAILABLE_ERROR_CODE = 'CONNECTION_NOT_AVAILABLE';
	public const REVOKE_FAILED_ERROR_CODE = 'AIASSISTANT_MCP_TOKEN_REVOKE_FAILED';

	/**
	 * Public because the refusal of the remote MCP prefilter in a region without the feature is
	 * worded by this very phrase.
	 */
	public const CONNECTION_NOT_AVAILABLE_MESSAGE = 'AIASSISTANT_MCP_TOKEN_CONNECTION_NOT_AVAILABLE';

	private const NETWORK_REVOKE_METHOD = 'mcp.token.revoke';

	private readonly McpIssuedTokenRepository $repository;
	private readonly RevocationService $revocationService;
	private readonly \Closure $networkCall;

	public function __construct(
		?McpIssuedTokenRepository $repository = null,
		?RevocationService $revocationService = null,
		?callable $networkCall = null,
	)
	{
		$this->repository = $repository ?? new McpIssuedTokenRepository();
		$this->revocationService = $revocationService ?? new RevocationService();
		$this->networkCall = $networkCall !== null
			? \Closure::fromCallable($networkCall)
			: function(string $method, array $parameters): array {
				$transport = $this->createPortalTransport();
				if ($transport === null)
				{
					return ['error' => 'Portal transport is unavailable'];
				}

				return (array)$transport->call($method, $parameters);
			};
	}

	/**
	 * The client of this method is the portal application, so the client id and secret authorize the
	 * request and no user token takes part in it. CBitrix24NetPortalTransport::init() is not it: its
	 * parent init() returns the transport of the current user profile whenever that user has a
	 * network token, and only falls back to the application. The application credentials come from
	 * the same CBitrix24NetOAuthInterface that fallback uses, and the request is bounded by the
	 * timeouts of the transport itself (SOCSERV_DEFAULT_HTTP_TIMEOUT, 10 seconds).
	 */
	private function createPortalTransport(): ?\CBitrix24NetPortalTransport
	{
		if (!Loader::includeModule('socialservices'))
		{
			return null;
		}

		$oauth = new \CBitrix24NetOAuthInterface();
		$clientId = (string)$oauth->getAppID();
		if ($clientId === '')
		{
			return null;
		}

		$transport = new \CBitrix24NetPortalTransport($clientId, (string)$oauth->getAppSecret());
		$transport->setNetworkNode($oauth->getNetworkNode());

		return $transport;
	}

	/**
	 * @param bool $isAdmin Whether the caller is an administrator of the portal
	 */
	public function revoke(int $id, int $userId, bool $isAdmin): Result
	{
		$result = new Result();
		try
		{
			$token = $this->repository->findById($id);
		}
		catch (\Throwable $exception)
		{
			$this->logFailure('Cannot read MCP issued token to revoke', $exception);

			return $result->addError($this->revokeFailedError());
		}

		if ($token === null || !($isAdmin || $token->userId === $userId))
		{
			// A row of another user, a missing one and an already closed one are the same answer:
			// telling them apart would report whether a connection of somebody else exists.
			return $result->addError(new Error(
				$this->message(self::CONNECTION_NOT_AVAILABLE_MESSAGE),
				self::CONNECTION_NOT_AVAILABLE_ERROR_CODE,
			));
		}

		$expiresAt = $token->expiresAt->getTimestamp();
		try
		{
			$revoked = $this->revocationService->revoke(
				$this->getCurrentAudience(),
				$token->puid,
				$token->iat,
				$expiresAt,
			);
		}
		catch (\Throwable $exception)
		{
			$this->logFailure('Cannot store MCP token revocation', $exception);
			$revoked = false;
		}

		if (!$revoked)
		{
			// The row stays: reporting a closed connection while the token still works would be worse
			// than an error the caller can repeat.
			return $result->addError($this->revokeFailedError());
		}

		try
		{
			$this->repository->deleteById($id);
		}
		catch (\Throwable $exception)
		{
			$this->logFailure('Cannot remove revoked MCP issued token', $exception);

			return $result->addError($this->revokeFailedError());
		}

		if ($expiresAt > time())
		{
			$this->requestNetworkCleanup($token);
		}

		$result->setData(['revoked' => true]);

		return $result;
	}

	/**
	 * The external cleanup runs after the local success and only for a token that is still alive:
	 * an expired one is rejected by the ordinary validators anyway. An unsupported method, an
	 * unreachable network and a failed logger are diagnosed, not returned.
	 */
	private function requestNetworkCleanup(McpIssuedToken $token): void
	{
		try
		{
			$response = ($this->networkCall)(self::NETWORK_REVOKE_METHOD, [
				'PUID' => $token->puid,
				'IAT' => $token->iat,
				'EXP' => $token->expiresAt->getTimestamp(),
			]);
			// Confirmed cleanup is the contract answer and nothing else: the REST envelope of the
			// transport carries it as result.revoked.
			if (($response['result']['revoked'] ?? null) === true)
			{
				return;
			}

			$error = $response['error'] ?? null;
			$this->logNetworkCleanupFailure(
				is_scalar($error) ? (string)$error : 'cleanup was not confirmed by the response',
			);
		}
		catch (\Throwable $exception)
		{
			$this->logFailure('Cannot request external MCP token cleanup', $exception);
		}
	}

	/**
	 * The audience of this portal, the one the bearer path verifies. The revocation service
	 * canonicalizes it, so no new identity is stored in the registry.
	 */
	private function getCurrentAudience(): string
	{
		return (string)parse_url(UrlManager::getInstance()->getHostUrl(), PHP_URL_HOST);
	}

	private function revokeFailedError(): Error
	{
		return new Error($this->message(self::REVOKE_FAILED_ERROR_CODE), self::REVOKE_FAILED_ERROR_CODE);
	}

	private function logNetworkCleanupFailure(string $reason): void
	{
		try
		{
			ServiceLocator::getInstance()->get(TracedLogger::class)->warning(
				'External MCP token cleanup was not confirmed',
				['reason' => $reason],
			);
		}
		catch (\Throwable)
		{
		}
	}

	private function logFailure(string $message, \Throwable $exception): void
	{
		try
		{
			ServiceLocator::getInstance()->get(TracedLogger::class)->warning(
				$message,
				['exceptionClass' => $exception::class],
			);
		}
		catch (\Throwable)
		{
		}
	}

	private function message(string $code): string
	{
		return (string)(Loc::getMessage($code) ?? $code);
	}
}
