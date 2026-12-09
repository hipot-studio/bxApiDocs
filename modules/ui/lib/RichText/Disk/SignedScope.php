<?php

declare(strict_types=1);

namespace Bitrix\UI\RichText\Disk;

use Bitrix\Main\Security\Sign\Signer;
use Bitrix\Main\Web\Json;
use Throwable;

final class SignedScope
{
	private const VERSION = 1;
	private const SALT = 'disk.rich-text.scope.v1';

	public function __construct(private readonly Signer $signer = new Signer())
	{
	}

	public function sign(
		int $userId,
		string $moduleId,
		string $providerClass,
		array $identity,
		string $nonce,
		int $expiresAt,
	): string
	{
		if (!$this->isValid($userId, $moduleId, $providerClass, $identity, $nonce, $expiresAt))
		{
			throw new \InvalidArgumentException('A complete rich text scope is required.');
		}

		$payload = Json::encode([
			'version' => self::VERSION,
			'userId' => $userId,
			'moduleId' => $moduleId,
			'providerClass' => $providerClass,
			'identity' => $identity,
			'nonce' => $nonce,
			'expiresAt' => $expiresAt,
		]);

		return $this->signer->sign(rtrim(strtr(base64_encode($payload), '+/', '-_'), '='), self::SALT);
	}

	/**
	 * @return array{moduleId: string, providerClass: string, identity: array, nonce: string, expiresAt: int}|null
	 */
	public function resolveForUser(string $signedScope, int $userId, int $now): ?array
	{
		if ($signedScope === '' || strlen($signedScope) > 8192 || $userId < 1 || $now < 1)
		{
			return null;
		}

		try
		{
			$encoded = $this->signer->unsign($signedScope, self::SALT);
			$decoded = base64_decode(strtr($encoded, '-_', '+/'), true);
			$payload = is_string($decoded) ? Json::decode($decoded) : null;
		}
		catch (Throwable)
		{
			return null;
		}

		if (
			!is_array($payload)
			|| count($payload) !== 7
			|| ($payload['version'] ?? null) !== self::VERSION
			|| ($payload['userId'] ?? null) !== $userId
			|| !is_string($payload['moduleId'] ?? null)
			|| !is_string($payload['providerClass'] ?? null)
			|| !is_array($payload['identity'] ?? null)
			|| !is_string($payload['nonce'] ?? null)
			|| !is_int($payload['expiresAt'] ?? null)
			|| $payload['expiresAt'] < $now
			|| !$this->isValid(
				$userId,
				$payload['moduleId'],
				$payload['providerClass'],
				$payload['identity'],
				$payload['nonce'],
				$payload['expiresAt'],
			)
		)
		{
			return null;
		}

		return [
			'moduleId' => $payload['moduleId'],
			'providerClass' => $payload['providerClass'],
			'identity' => $payload['identity'],
			'nonce' => $payload['nonce'],
			'expiresAt' => $payload['expiresAt'],
		];
	}

	private function isValid(
		int $userId,
		string $moduleId,
		string $providerClass,
		array $identity,
		string $nonce,
		int $expiresAt,
	): bool
	{
		if (
			$userId < 1
			|| $expiresAt < 1
			|| preg_match('/^[a-z][a-z0-9_.]{0,63}$/D', $moduleId) !== 1
			|| preg_match('/^[a-zA-Z0-9_-]{16,128}$/D', $nonce) !== 1
			|| $identity === []
			|| strlen(Json::encode($identity)) > 2048
		)
		{
			return false;
		}

		$moduleNamespace = str_replace(' ', '', ucwords(str_replace(['.', '_'], ' ', $moduleId)));

		$prefix = 'Bitrix\\' . $moduleNamespace . '\\';

		return strncasecmp($providerClass, $prefix, strlen($prefix)) === 0
			&& preg_match('/^Bitrix\\\\[A-Za-z][A-Za-z0-9_]*(?:\\\\[A-Za-z][A-Za-z0-9_]*)+$/D', $providerClass) === 1;
	}
}
