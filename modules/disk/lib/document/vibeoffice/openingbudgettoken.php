<?php

declare(strict_types=1);

namespace Bitrix\Disk\Document\Vibeoffice;

use Bitrix\Main\ArgumentException;
use Bitrix\Main\Security\Sign\BadSignatureException;
use Bitrix\Main\Security\Sign\Signer;
use Bitrix\Main\Web\Json;

/** Carries the deadline across unified-link and editor shell retries; it does not grant access to the document. */
final class OpeningBudgetToken
{
	public const QUERY_PARAMETER = 'disk_vo_open_budget';
	private const SIGNATURE_SALT = 'disk_vibeoffice_open_budget_v1';
	private readonly \Closure $wallClock;

	public function __construct(?\Closure $wallClock = null)
	{
		$this->wallClock = $wallClock ?? static fn(): float => microtime(true);
	}

	public static function shellScope(int $documentSessionId, int $userId): array
	{
		return [
			'channel' => 'shell',
			'documentSessionId' => $documentSessionId,
			'userId' => $userId,
		];
	}

	public static function shortLinkScope(int $shortLinkId, int $userId): array
	{
		return [
			'channel' => 'short-link-admission',
			'shortLinkId' => $shortLinkId,
			'userId' => $userId,
		];
	}

	public function issue(?OpeningBudget $budget, array $scope, ?OpeningOperation $operation = null): string
	{
		$payload = [
			'scope' => $scope,
			'budgetIssuedAt' => ($this->wallClock)(),
		];
		if ($budget !== null)
		{
			$payload['openingBudget'] = $budget->toArray();
		}
		if ($operation !== null)
		{
			$payload['operationStartedAt'] = $operation->startedAt();
			if ($operation->isExhausted())
			{
				$payload['operationExhausted'] = true;
			}
		}

		return (new Signer())->sign(base64_encode(Json::encode($payload)), self::SIGNATURE_SALT);
	}

	public function restore(string $token, array $scope): ?OpeningBudget
	{
		$payload = $this->readPayload($token, $scope);
		if ($payload === null)
		{
			return new OpeningBudget(0);
		}
		if (!array_key_exists('openingBudget', $payload))
		{
			return null;
		}

		return OpeningBudget::fromTrustedOpening($payload, $this->wallClock) ?? new OpeningBudget(0);
	}

	public function restoreOperation(string $token, array $scope): ?OpeningOperation
	{
		$payload = $this->readPayload($token, $scope);

		return $payload === null ? null : OpeningOperation::fromTrustedOpening($payload, $this->wallClock);
	}

	public function operationForRequest(mixed $token, array $scope): OpeningOperation
	{
		if ($token === null)
		{
			return OpeningOperation::startedAtRequest($this->wallClock);
		}
		if (is_string($token))
		{
			$operation = $this->restoreOperation($token, $scope);
			if ($operation !== null)
			{
				return $operation;
			}
		}

		return OpeningOperation::exhausted($this->wallClock);
	}

	private function readPayload(string $token, array $scope): ?array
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
