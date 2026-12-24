<?php

declare(strict_types=1);

namespace Bitrix\Disk\Document\Vibeoffice\Open;

use Bitrix\Disk\Document\Models\DocumentSession;
use Bitrix\Disk\Document\Vibeoffice\DocumentSessionManager;
use Bitrix\Main\Security\Sign\Signer;

final class RecoverySuccessor
{
	public const LEGACY_REPLACEMENT_CONTEXT_KEY = 'legacyRecoveryReplacement';

	private const RETRY_PREFIX = 'vo-retry-';
	private const REPLACEMENT_PREFIX = 'vo-replacement-';

	public readonly string $replacementHash;

	public function __construct(
		private readonly string $traceId,
		private readonly string $visitor,
		private readonly string $key,
		public readonly int $previousSessionId,
		public readonly string $previousOpenId,
		public readonly bool $usedReplacement,
	)
	{
		$this->replacementHash = self::replacement($traceId, $visitor, $key);
	}

	public static function next(string $hash, int $sessionId, bool $signed): string
	{
		$next = hash('sha256', 'vibeoffice-open-recovery|' . $hash . '|' . $sessionId);
		if (self::isReplacement($hash))
		{
			return self::REPLACEMENT_PREFIX . $next;
		}

		return $signed ? self::retry($next) : $next;
	}

	public static function retry(string $hash): string
	{
		return self::RETRY_PREFIX . $hash;
	}

	public function retryAfter(string $hostOpenId): string
	{
		$signature = self::signature($this->traceId, $hostOpenId, $this->visitor, 'edit', $this->key);

		return self::retry(hash('sha256', $signature));
	}

	public function matchesRetry(DocumentSession $session): bool
	{
		$vo = DocumentSessionManager::extractVoMetadata($session);

		return self::isRetry($session->getExternalHash())
			|| ($vo[self::LEGACY_REPLACEMENT_CONTEXT_KEY] ?? null) === $this->replacementHash;
	}

	public static function legacyHash(string $hash): ?string
	{
		return self::isRetry($hash) ? substr($hash, strlen(self::RETRY_PREFIX)) : null;
	}

	public static function signature(
		string $traceId,
		string $hostOpenId,
		string $visitor,
		string $mode,
		string $key,
	): string
	{
		return (new Signer())->getSignature(
			implode('|', [$traceId, $hostOpenId, $visitor, $mode, $key]), 'disk_vibeoffice_open_successor_v1',
		);
	}

	public static function replacement(string $traceId, string $visitor, string $key): string
	{
		$signature = (new Signer())->getSignature(
			implode('|', [$traceId, $visitor, $key]),
			'disk_vibeoffice_recovery_replacement_v1',
		);

		return self::REPLACEMENT_PREFIX . hash('sha256', $signature);
	}

	public static function isRetry(string $hash): bool
	{
		return str_starts_with($hash, self::RETRY_PREFIX);
	}

	public static function isReplacement(string $hash): bool
	{
		return str_starts_with($hash, self::REPLACEMENT_PREFIX);
	}
}
