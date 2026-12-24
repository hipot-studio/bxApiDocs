<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Request\Service\Authentication;

use Bitrix\AiAssistant\Exceptions\AccessDeniedException;
use Bitrix\AiAssistant\Request\Dto\RequestSubjectDto;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\Context;
use Bitrix\Main\Security\Sign\BadSignatureException;
use Bitrix\Main\Security\Sign\TimeSigner;
use Bitrix\Main\Web\Json;
use InvalidArgumentException;

class RequestSignerService
{
	public const HEADER_NAME = 'X-Signed-User-Id';
	protected const SIGNER_NAMESPACE = 'aiassistant.mcp.tools';
	protected const SESSION_ID_SIGNER_NAMESPACE = 'aiassistant.context.data';
	protected const SIGNATURE_TIME = '+1 hour';
	// We constrain the full X-Signed-User-Id header line (name + ": " + token + CRLF),
	// not the raw token: that line is what proxies and servers measure against their
	// per-header limits. 8 KiB matches the default of Nginx large_client_header_buffers
	// and Apache LimitRequestFieldSize, which are the tightest common ceilings.
	protected const MAX_HEADER_LINE_BYTES = 8192;

	protected TimeSigner $signer;

	public function getSignedIdFromHeader(): string
	{
		$request = Context::getCurrent()?->getRequest();
		if ($request === null)
		{
			throw new AccessDeniedException("Unauthenticated");
		}

		return (string)$request->getHeader(self::HEADER_NAME);
	}

	public function sign(int $userId): string
	{
		return $this->getSigner()->sign((string)$userId, self::SIGNATURE_TIME, self::SIGNER_NAMESPACE);
	}

	public function signSessionId(string $sessionId): string
	{
		return $this->getSigner()->sign($sessionId, self::SIGNATURE_TIME, self::SESSION_ID_SIGNER_NAMESPACE);
	}

	/**
	 * Signs a subject (userId + optional payload) producing a TimeSigner-protected token.
	 *
	 * Empty $payload yields a byte-for-byte legacy token (same as sign($userId)).
	 * Non-empty $payload is wrapped into envelope {userId, payload}, base64url-encoded
	 * and signed under the same namespace/TTL as legacy tokens.
	 *
	 * Token is signed but NOT encrypted — never put secrets into payload.
	 *
	 * @throws InvalidArgumentException When the resulting header line (name + ": " +
	 *                                  token + CRLF) would exceed MAX_HEADER_LINE_BYTES.
	 *                                  Accounts for base64url expansion and TimeSigner's
	 *                                  timestamp+signature suffix on top of the payload.
	 */
	public function signSubject(int $userId, array $payload = []): string
	{
		if ($payload === [])
		{
			return $this->sign($userId);
		}

		$envelope = ['userId' => $userId, 'payload' => $payload];
		$encoded = rtrim(strtr(base64_encode(Json::encode($envelope)), '+/', '-_'), '=');
		$token = $this->getSigner()->sign($encoded, self::SIGNATURE_TIME, self::SIGNER_NAMESPACE);

		// The same token travels in two header lines: X-Signed-User-Id (McpProxyAuthorization)
		// and Authorization: Bearer ... (internal MCP via McpServerBuilder ->
		// MartaMcpServerDto::createWithBearerToken). Use the larger overhead so the token
		// fits under MAX_HEADER_LINE_BYTES in both places.
		$headerOverhead = max(
			strlen(self::HEADER_NAME) + strlen(': ') + 2,
			strlen('Authorization: Bearer ') + 2,
		);
		if (strlen($token) > self::MAX_HEADER_LINE_BYTES - $headerOverhead)
		{
			throw new InvalidArgumentException('Signed subject token exceeds header size limit');
		}

		return $token;
	}

	/**
	 * @param string $signedValue
	 * @return int
	 * @throws BadSignatureException
	 */
	public function unsign(string $signedValue): int
	{
		return $this->unsignSubject($signedValue)->userId;
	}

	/**
	 * Verifies signature and decodes signed subject token.
	 *
	 * Accepts both legacy (userId-only) and envelope (userId+payload) formats.
	 * Any decode/parse problem is normalised to BadSignatureException so
	 * authorization filters do not need to handle additional exception classes.
	 *
	 * @throws BadSignatureException
	 */
	public function unsignSubject(string $signedValue): RequestSubjectDto
	{
		$raw = $this->getSigner()->unsign($signedValue, self::SIGNER_NAMESPACE);

		if ($raw !== '' && preg_match('/^\d+$/', $raw) === 1)
		{
			return new RequestSubjectDto((int)$raw);
		}

		$json = base64_decode(strtr($raw, '-_', '+/'), true);
		if ($json === false)
		{
			throw new BadSignatureException('Invalid subject payload encoding');
		}

		try
		{
			$data = Json::decode($json);
		}
		catch (ArgumentException $e)
		{
			throw new BadSignatureException('Invalid subject JSON', previous: $e);
		}

		if (!is_array($data) || !isset($data['userId']) || !is_int($data['userId']))
		{
			throw new BadSignatureException('Invalid subject envelope');
		}

		$payload = (isset($data['payload']) && is_array($data['payload'])) ? $data['payload'] : [];

		return new RequestSubjectDto($data['userId'], $payload);
	}

	public function resolveSignedUserId(string $signedUserId): int
	{
		$signedUserId = trim($signedUserId);
		if ($signedUserId === '')
		{
			throw new BadSignatureException('Empty signed user id');
		}

		$userId = $this->unsign($signedUserId);
		if ($userId <= 0)
		{
			throw new BadSignatureException('Signed user id resolved to a non-positive user id');
		}

		return $userId;
	}

	/**
	 * @param string $signedSessionId
	 * @return string
	 * @throws BadSignatureException
	 */
	public function unsignSessionId(string $signedSessionId): string
	{
		return $this->getSigner()->unsign($signedSessionId, self::SESSION_ID_SIGNER_NAMESPACE);
	}

	public function getHeaderName(): string
	{
		return $this::HEADER_NAME;
	}

	public function checkSecret(?string $secret): bool
	{
		if (empty($secret))
		{
			return false;
		}

		try
		{
			$result = $this->unsign($secret);

			return !empty($result);

		}
		catch (BadSignatureException)
		{
			return false;
		}
	}

	protected function getSigner(): TimeSigner
	{
		if (!isset($this->signer))
		{
			$this->signer = new TimeSigner();
		}

		return $this->signer;
	}

}
