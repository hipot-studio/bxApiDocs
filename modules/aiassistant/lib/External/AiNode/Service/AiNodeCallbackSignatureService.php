<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\External\AiNode\Service;

use Bitrix\AiAssistant\External\AiNode\Enum\CallbackSignatureStatus;
use Bitrix\Main\Security\Sign\Signer;

/**
 * Signs the request id carried by the AI node error callback address, so a rejection that comes
 * without the signed body uuid can still be bound to its request.
 *
 * Format: `{expiresAt}.{hmac}`, where hmac covers `{requestId}|{expiresAt}`.
 */
final class AiNodeCallbackSignatureService
{
	public const QUERY_PARAM = 'rsig';
	// Covers the queue redelivery window.
	public const LIFETIME = 259200;

	private const SALT = 'aiassistant.node.callback';
	private const SEPARATOR = '.';

	private readonly Signer $signer;

	public function __construct(?Signer $signer = null)
	{
		$this->signer = $signer ?? new Signer();
	}

	public function issue(string $requestId, ?int $now = null): string
	{
		$expiresAt = (string)(($now ?? time()) + self::LIFETIME);

		return $expiresAt . self::SEPARATOR . $this->sign($requestId, $expiresAt);
	}

	/**
	 * The signature is checked before the expiry, so an expired forgery is reported as invalid.
	 */
	public function verify(string $requestId, string $signature, ?int $now = null): CallbackSignatureStatus
	{
		$parts = explode(self::SEPARATOR, $signature);
		if ($requestId === '' || count($parts) !== 2)
		{
			return CallbackSignatureStatus::Invalid;
		}

		[$expiresAt, $hmac] = $parts;
		if (preg_match('/^[0-9]+$/D', $expiresAt) !== 1 || $hmac === '')
		{
			return CallbackSignatureStatus::Invalid;
		}

		if (!hash_equals($this->sign($requestId, $expiresAt), $hmac))
		{
			return CallbackSignatureStatus::Invalid;
		}

		if ((int)$expiresAt < ($now ?? time()))
		{
			return CallbackSignatureStatus::Expired;
		}

		return CallbackSignatureStatus::Valid;
	}

	private function sign(string $requestId, string $expiresAt): string
	{
		return $this->signer->getSignature($requestId . '|' . $expiresAt, self::SALT);
	}
}
