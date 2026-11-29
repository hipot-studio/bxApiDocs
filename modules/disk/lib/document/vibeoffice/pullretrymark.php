<?php

declare(strict_types=1);

namespace Bitrix\Disk\Document\Vibeoffice;

use Bitrix\Main\ArgumentException;
use Bitrix\Main\HttpRequest;
use Bitrix\Main\Security\Sign\BadSignatureException;
use Bitrix\Main\Security\Sign\Signer;
use Bitrix\Main\Web\Json;
use Bitrix\Main\Web\Uri;

final class PullRetryMark
{
	public const QUERY_PARAMETER = 'disk_vo_pull_retry';
	public const SIGNATURE_SALT = 'disk_vibeoffice_pull_retry_v1';
	public const TTL_SECONDS = 300;
	public const ERROR_EXPIRED = 'vibeoffice_open_deadline';
	private readonly \Closure $wallClock;

	public function __construct(?\Closure $wallClock = null)
	{
		$this->wallClock = $wallClock ?? static fn(): int => time();
	}

	public function issue(
		int $objectId, ?int $versionId, int $userId, ?int $admissionId = null, bool $retiringOriginal = false,
	): string
	{
		$payload = [
			'objectId' => $objectId,
			'versionId' => $versionId,
			'userId' => $userId,
			'issuedAt' => ($this->wallClock)(),
		];
		if ($admissionId !== null)
		{
			$payload['admissionId'] = $admissionId;
			if ($retiringOriginal)
			{
				$payload['retiringOriginal'] = true;
			}
		}

		return (new Signer())->sign(base64_encode(Json::encode($payload)), self::SIGNATURE_SALT);
	}

	public function isValid(?string $token, int $objectId, ?int $versionId, int $userId): bool
	{
		$payload = $this->read($token, $objectId, $versionId, $userId);

		return $payload !== null && !$this->isExpired($payload);
	}

	/** @return array{id: int, expired: bool, retiringOriginal?: bool}|null */
	public function restoreAdmission(?string $token, int $objectId, int $userId): ?array
	{
		$payload = $this->read($token, $objectId, null, $userId);
		if ($payload === null)
		{
			return null;
		}

		$id = $payload['admissionId'] ?? null;

		if (!is_int($id) || $id <= 0)
		{
			return null;
		}
		$result = ['id' => $id, 'expired' => $this->isExpired($payload)];
		if (($payload['retiringOriginal'] ?? false) === true)
		{
			$result['retiringOriginal'] = true;
		}

		return $result;
	}

	public static function fromRequest(HttpRequest $request): ?string
	{
		$token = $request->getQuery(self::QUERY_PARAMETER);

		return is_string($token) ? $token : null;
	}

	private function read(?string $token, int $objectId, ?int $versionId, int $userId): ?array
	{
		if ($token === null || $token === '' || strlen($token) > 4096)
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

		if (
			!is_array($payload)
			|| ($payload['objectId'] ?? null) !== $objectId
			|| ($payload['versionId'] ?? null) !== $versionId
			|| ($payload['userId'] ?? null) !== $userId
			|| !is_int($payload['issuedAt'] ?? null)
		)
		{
			return null;
		}

		return $payload;
	}

	private function isExpired(array $payload): bool
	{
		return ($this->wallClock)() - $payload['issuedAt'] > self::TTL_SECONDS;
	}

	public static function withMark(string $url, string $token): string
	{
		return (new Uri($url))->addParams([self::QUERY_PARAMETER => $token])->getUri();
	}

	public static function stripOpeningParameters(string $url): string
	{
		return (new Uri($url))
			->deleteParams([self::QUERY_PARAMETER, OpeningBudgetToken::QUERY_PARAMETER])
			->getUri()
		;
	}
}
