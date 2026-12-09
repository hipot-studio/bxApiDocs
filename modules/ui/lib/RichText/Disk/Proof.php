<?php

declare(strict_types=1);

namespace Bitrix\UI\RichText\Disk;

use Bitrix\Main\Security\Sign\Signer;
use Bitrix\Main\Web\Json;
use Throwable;

final class Proof
{
	private const VERSION = 1;
	private const SALT = 'disk.rich-text.proof.v1';
	private const SELECTION_LIFETIME = 86400;
	public const MAX_OBJECTS = 50;

	public function __construct(private readonly Signer $signer = new Signer())
	{
	}

	/** @param list<int> $objectIds */
	public function sign(string $signedScope, int $userId, string $origin, array $objectIds, int $now): ?string
	{
		$claims = (new SignedScope())->resolveForUser($signedScope, $userId, $now);
		if ($claims === null || !$this->validObjects($origin, $objectIds))
		{
			return null;
		}

		$expiresAt = $origin === 'selected'
			? min($claims['expiresAt'], $now + self::SELECTION_LIFETIME)
			: $claims['expiresAt'];
		$payload = Json::encode([
			'version' => self::VERSION,
			'scope' => $signedScope,
			'userId' => $userId,
			'origin' => $origin,
			'objectIds' => $objectIds,
			'expiresAt' => $expiresAt,
		]);

		return $this->signer->sign(rtrim(strtr(base64_encode($payload), '+/', '-_'), '='), self::SALT);
	}

	/** @param list<int> $objectIds */
	public function verify(
		string $proof,
		string $signedScope,
		int $userId,
		string $origin,
		array $objectIds,
		int $now,
	): bool
	{
		if (
			$proof === ''
			|| strlen($proof) > 16384
			|| !$this->validObjects($origin, $objectIds)
			|| (new SignedScope())->resolveForUser($signedScope, $userId, $now) === null
		)
		{
			return false;
		}

		try
		{
			$encoded = $this->signer->unsign($proof, self::SALT);
			$decoded = base64_decode(strtr($encoded, '-_', '+/'), true);
			$payload = is_string($decoded) ? Json::decode($decoded) : null;
		}
		catch (Throwable)
		{
			return false;
		}

		return is_array($payload)
			&& count($payload) === 6
			&& ($payload['version'] ?? null) === self::VERSION
			&& ($payload['scope'] ?? null) === $signedScope
			&& ($payload['userId'] ?? null) === $userId
			&& ($payload['origin'] ?? null) === $origin
			&& ($payload['objectIds'] ?? null) === $objectIds
			&& is_int($payload['expiresAt'] ?? null)
			&& $payload['expiresAt'] >= $now;
	}

	private function validObjects(string $origin, array $objectIds): bool
	{
		if (
			!in_array($origin, ['upload', 'selected'], true)
			|| $objectIds === []
			|| count($objectIds) > self::MAX_OBJECTS
			|| ($origin === 'upload' && count($objectIds) !== 1)
			|| !array_is_list($objectIds)
		)
		{
			return false;
		}

		foreach ($objectIds as $objectId)
		{
			if (!is_int($objectId) || $objectId < 1)
			{
				return false;
			}
		}

		return count(array_unique($objectIds)) === count($objectIds);
	}
}
