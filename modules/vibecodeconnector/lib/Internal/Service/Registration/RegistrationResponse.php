<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Service\Registration;

use Bitrix\Vibecodeconnector\Internal\Exception\Registration\InvalidResponseException;

final readonly class RegistrationResponse
{
	public function __construct(
		public string $iss,
		public string $publicKey,
		public string $portalId,
		public int $ttlSeconds,
	) {
	}

	public static function fromData(array $data): self
	{
		$iss = (string)($data['iss'] ?? '');
		$publicKey = (string)($data['public_key'] ?? $data['vibecode_public_key'] ?? '');
		$portalId = (string)($data['portal_id'] ?? '');
		$ttlSeconds = (int)($data['ttl_seconds'] ?? 0);

		if ($iss === '' || $publicKey === '' || $portalId === '' || $ttlSeconds <= 0)
		{
			throw new InvalidResponseException();
		}

		return new self(
			iss: $iss,
			publicKey: $publicKey,
			portalId: $portalId,
			ttlSeconds: $ttlSeconds,
		);
	}
}
