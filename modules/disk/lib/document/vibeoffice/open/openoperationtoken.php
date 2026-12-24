<?php

declare(strict_types=1);

namespace Bitrix\Disk\Document\Vibeoffice\Open;

use Bitrix\Disk\Document\Vibeoffice\OpeningOperation;
use Bitrix\Disk\Document\Vibeoffice\OpeningTokenSigner;

final class OpenOperationToken
{
	/**
	 * @param array<string, int> $waits
	 * @param array{mode: string, key: string, sessionId: int, hostOpenId: string, viewReason: ?OpenReason}|null $stage
	 */
	private function __construct(
		private readonly array $scope,
		private readonly string $traceId,
		private readonly OpeningOperation $operation,
		private array $waits = [],
		private ?OpenReason $lastWaitReason = null,
		private ?array $stage = null,
		private bool $readmitStage = false,
		private bool $usedReplacement = false,
		private bool $deferredRecord = false,
		private ?bool $platformResponded = false,
	)
	{
	}

	public static function start(int $userId, int $objectId, string $traceId, ?OpeningOperation $operation = null): self
	{
		if (!self::isTraceId($traceId))
		{
			throw new \InvalidArgumentException('Invalid open operation trace ID.');
		}

		return new self(self::scope($userId, $objectId), $traceId, $operation ?? OpeningOperation::startedAtRequest());
	}

	public static function restore(
		?string $signed,
		int $userId,
		int $objectId,
		?\Closure $wallClock = null,
	): ?self
	{
		if ($signed === null)
		{
			return null;
		}

		$scope = self::scope($userId, $objectId);
		$payload = OpeningTokenSigner::restore($signed, $scope);
		if ($payload === null)
		{
			return null;
		}

		$traceId = $payload['traceId'] ?? null;
		$operation = OpeningOperation::fromTrustedOpening($payload, $wallClock);
		$waits = $payload['waits'] ?? null;
		if (!self::isTraceId($traceId) || $operation === null || !is_array($waits))
		{
			return null;
		}

		foreach ($waits as $reason => $count)
		{
			if (!is_string($reason) || OpenReason::tryFrom($reason) === null || !is_int($count) || $count <= 0)
			{
				return null;
			}
		}

		$lastWait = $payload['lastWaitReason'] ?? null;
		$lastWaitReason = is_string($lastWait) ? OpenReason::tryFrom($lastWait) : null;
		$invalidLastWait = $lastWaitReason === null
			? $lastWait !== null || $waits !== []
			: !isset($waits[$lastWaitReason->value]);
		if ($invalidLastWait)
		{
			return null;
		}

		$stagePayload = $payload['stage'] ?? null;
		$stage = self::restoreStage($stagePayload);
		if ($stagePayload !== null && $stage === null)
		{
			return null;
		}

		$readmit = $payload['readmitStage'] ?? false;
		$replaced = $payload['usedReplacement'] ?? false;
		$deferredRecord = $payload['deferredRecord'] ?? false;
		// Older signed tokens do not record whether the platform replied.
		$platformResponded = $payload['platformResponded'] ?? null;
		if (!is_bool($readmit) || !is_bool($replaced) || !is_bool($deferredRecord) || ($readmit && $stage === null))
		{
			return null;
		}
		if ($platformResponded !== null && !is_bool($platformResponded))
		{
			return null;
		}

		return new self($scope, $traceId, $operation, $waits, $lastWaitReason, $stage, $readmit, $replaced, $deferredRecord, $platformResponded);
	}

	public function withWait(OpenReason $reason): self
	{
		$next = clone $this;
		$next->waits[$reason->value] = ($next->waits[$reason->value] ?? 0) + 1;
		$next->lastWaitReason = $reason;

		return $next;
	}

	public function operation(): OpeningOperation
	{
		return $this->operation;
	}

	public function traceId(): string
	{
		return $this->traceId;
	}

	/** @return array<string, int> */
	public function waits(): array
	{
		return $this->waits;
	}

	public function lastWaitReason(): ?OpenReason
	{
		return $this->lastWaitReason;
	}

	public function withPlatformResponse(): self
	{
		$next = clone $this;
		$next->platformResponded = true;

		return $next;
	}

	public function hasNoPlatformResponse(): bool
	{
		return $this->platformResponded === false;
	}

	public function withStage(
		string $mode,
		string $key,
		int $sessionId,
		string $hostOpenId,
		?OpenReason $viewReason,
	): self
	{
		if (!self::isValidStage($mode, $key, $sessionId, $hostOpenId, $viewReason))
		{
			throw new \InvalidArgumentException('Invalid open operation stage.');
		}

		$next = clone $this;
		$next->readmitStage = false;
		$next->stage = [
			'mode' => $mode,
			'key' => $key,
			'sessionId' => $sessionId,
			'hostOpenId' => $hostOpenId,
			'viewReason' => $viewReason,
		];

		return $next;
	}

	/** @return array{mode: string, key: string, sessionId: int, hostOpenId: string, viewReason: ?OpenReason}|null */
	public function stage(): ?array
	{
		return $this->stage;
	}

	public function needsReadmission(): bool
	{
		return $this->readmitStage;
	}

	public function usedReplacement(): bool
	{
		return $this->usedReplacement;
	}

	public function hasDeferredRecord(): bool
	{
		return $this->deferredRecord;
	}

	public function withDeferredRecord(): self
	{
		$next = clone $this;
		$next->deferredRecord = true;

		return $next;
	}

	public function readmitStage(bool $replace = false): self
	{
		if ($this->stage === null || ($replace && $this->usedReplacement))
		{
			throw new \LogicException('No opening stage available for readmission.');
		}
		$next = clone $this;
		$next->readmitStage = true;
		$next->usedReplacement = $this->usedReplacement || $replace;

		return $next;
	}

	public function withoutStage(): self
	{
		$next = clone $this;
		$next->stage = null;
		$next->readmitStage = false;

		return $next;
	}

	public function sign(): string
	{
		$payload = [
			'traceId' => $this->traceId,
			'operationStartedAt' => $this->operation->startedAt(),
			'readmitStage' => $this->readmitStage,
			'usedReplacement' => $this->usedReplacement,
			'waits' => $this->waits,
			'lastWaitReason' => $this->lastWaitReason?->value,
			'platformResponded' => $this->platformResponded,
		];
		if ($this->stage !== null)
		{
			$stage = $this->stage;
			$stage['viewReason'] = $stage['viewReason']?->value;
			$payload['stage'] = $stage;
		}
		if ($this->operation->isExhausted())
		{
			$payload['operationExhausted'] = true;
		}
		if ($this->deferredRecord)
		{
			$payload['deferredRecord'] = true;
		}

		return OpeningTokenSigner::sign($payload, $this->scope);
	}

	private static function scope(int $userId, int $objectId): array
	{
		return [
			'channel' => 'open-operation',
			'userId' => $userId,
			'objectId' => $objectId,
		];
	}

	private static function isTraceId(mixed $traceId): bool
	{
		return is_string($traceId) && preg_match('/\A[a-f0-9]{32}\z/', $traceId) === 1;
	}

	private static function restoreStage(mixed $stage): ?array
	{
		if (!is_array($stage))
		{
			return null;
		}

		$mode = $stage['mode'] ?? null;
		$key = $stage['key'] ?? null;
		$sessionId = $stage['sessionId'] ?? null;
		$hostOpenId = $stage['hostOpenId'] ?? null;
		$rawViewReason = $stage['viewReason'] ?? null;
		$viewReason = is_string($rawViewReason) ? OpenReason::tryFrom($rawViewReason) : null;
		if (
			($rawViewReason !== null && $viewReason === null)
			|| !self::isValidStage($mode, $key, $sessionId, $hostOpenId, $viewReason)
		)
		{
			return null;
		}

		return [
			'mode' => $mode,
			'key' => $key,
			'sessionId' => $sessionId,
			'hostOpenId' => $hostOpenId,
			'viewReason' => $viewReason,
		];
	}

	private static function isValidStage(
		mixed $mode,
		mixed $key,
		mixed $sessionId,
		mixed $hostOpenId,
		?OpenReason $viewReason,
	): bool
	{
		return is_int($sessionId) && $sessionId > 0
			&& is_string($hostOpenId) && preg_match('/\A[A-Za-z0-9_.-]{1,128}\z/', $hostOpenId) === 1
			&& match ($mode)
			{
				'edit' => $key === 'edit' && $viewReason === null,
				'view' => $key === 'edit' || $key === 'overflow',
				default => false,
			}
		;
	}
}
