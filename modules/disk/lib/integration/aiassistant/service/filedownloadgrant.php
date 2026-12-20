<?php

declare(strict_types=1);

namespace Bitrix\Disk\Integration\AiAssistant\Service;

use Bitrix\Main\Security\Sign\TimeSigner;
use Bitrix\Main\Web\Json;
use InvalidArgumentException;

final class FileDownloadGrant
{
	public const PURPOSE = 'disk.mcp.download';

	private const VERSION = 1;
	private const UNIFIED_LINK_VERSION = 2;
	private const UNIFIED_LINK_MODE = 'unified_link';
	private const TTL_SECONDS = 300;
	private const PAYLOAD_KEYS = ['o', 'p', 'u', 'v'];
	private const UNIFIED_LINK_PAYLOAD_KEYS = ['m', 'o', 'p', 'u', 'v'];

	/**
	 * Issues a short-lived grant for downloading the current file content.
	 *
	 * @param int $userId
	 * @param int $objectId
	 * @param bool $useUnifiedLink
	 * @return array{token: string, expiresAt: int}
	 */
	public static function issue(int $userId, int $objectId, bool $useUnifiedLink = false): array
	{
		if ($userId <= 0 || $objectId <= 0)
		{
			throw new InvalidArgumentException('User and object ids must be greater than zero.');
		}

		$expiresAt = time() + self::TTL_SECONDS;
		$payload = [
			'v' => $useUnifiedLink ? self::UNIFIED_LINK_VERSION : self::VERSION,
			'p' => self::PURPOSE,
			'u' => $userId,
			'o' => $objectId,
		];
		if ($useUnifiedLink)
		{
			$payload['m'] = self::UNIFIED_LINK_MODE;
		}

		return [
			'token' => (new TimeSigner())->sign(self::encodePayload($payload), $expiresAt, self::PURPOSE),
			'expiresAt' => $expiresAt,
		];
	}

	/**
	 * Opens a valid short-lived download grant.
	 *
	 * @param string $token
	 * @return array{userId: int, objectId: int, useUnifiedLink?: true}|null
	 */
	public static function open(string $token): ?array
	{
		if ($token === '')
		{
			return null;
		}

		try
		{
			$encodedPayload = (new TimeSigner())->unsign($token, self::PURPOSE);
			$payload = self::decodePayload($encodedPayload);
		}
		catch (\Throwable)
		{
			return null;
		}

		if (!self::isValidPayload($payload))
		{
			return null;
		}

		$grant = [
			'userId' => $payload['u'],
			'objectId' => $payload['o'],
		];
		if ($payload['v'] === self::UNIFIED_LINK_VERSION)
		{
			$grant['useUnifiedLink'] = true;
		}

		return $grant;
	}

	private static function encodePayload(array $payload): string
	{
		return rtrim(strtr(base64_encode(Json::encode($payload)), '+/', '-_'), '=');
	}

	private static function decodePayload(string $encodedPayload): ?array
	{
		if (!preg_match('/^[A-Za-z0-9_-]+$/D', $encodedPayload))
		{
			return null;
		}

		$paddingLength = (4 - strlen($encodedPayload) % 4) % 4;
		$decodedPayload = base64_decode(
			strtr($encodedPayload, '-_', '+/') . str_repeat('=', $paddingLength),
			true,
		);
		if (!is_string($decodedPayload))
		{
			return null;
		}

		try
		{
			$payload = Json::decode($decodedPayload);
		}
		catch (\Throwable)
		{
			return null;
		}

		return is_array($payload) ? $payload : null;
	}

	private static function isValidPayload(?array $payload): bool
	{
		if ($payload === null)
		{
			return false;
		}

		$keys = array_keys($payload);
		sort($keys);
		$validVersion = match ($payload['v'] ?? null)
		{
			self::VERSION => $keys === self::PAYLOAD_KEYS,
			self::UNIFIED_LINK_VERSION => $keys === self::UNIFIED_LINK_PAYLOAD_KEYS
				&& $payload['m'] === self::UNIFIED_LINK_MODE,
			default => false,
		};

		return $validVersion
			&& $payload['p'] === self::PURPOSE
			&& is_int($payload['u'])
			&& $payload['u'] > 0
			&& is_int($payload['o'])
			&& $payload['o'] > 0;
	}
}
