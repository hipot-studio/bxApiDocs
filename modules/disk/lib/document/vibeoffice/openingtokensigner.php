<?php

declare(strict_types=1);

namespace Bitrix\Disk\Document\Vibeoffice;

use Bitrix\Main\ArgumentException;
use Bitrix\Main\Security\Sign\BadSignatureException;
use Bitrix\Main\Security\Sign\Signer;
use Bitrix\Main\Web\Json;

final class OpeningTokenSigner
{
	private const SIGNATURE_SALT = 'disk_vibeoffice_open_budget_v1';

	public static function sign(array $payload, array $scope): string
	{
		return (new Signer())->sign(
			base64_encode(Json::encode(['scope' => $scope] + $payload)),
			self::SIGNATURE_SALT,
		);
	}

	public static function restore(string $token, array $scope): ?array
	{
		if ($token === '' || strlen($token) > 4096)
		{
			return null;
		}

		try
		{
			$decoded = base64_decode((new Signer())->unsign($token, self::SIGNATURE_SALT), true);
			$payload = $decoded === false ? null : Json::decode($decoded);
		}
		catch (BadSignatureException|ArgumentException)
		{
			return null;
		}

		return is_array($payload) && ($payload['scope'] ?? null) === $scope ? $payload : null;
	}
}
