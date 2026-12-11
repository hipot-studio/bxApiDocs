<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Duplicate;

interface SearchBucketStorageInterface
{
	public function restartIterationPage(int $runId): array;

	public function cleanupPage(int $runId, string $mode, int $threshold, bool $deleteResults): bool;

	public function cleanup(
		int $runId,
		string $mode,
		int $threshold,
		bool $deleteResults,
		string $lockOwner,
	): bool;

	public function savePortion(int $runId, array $rows, int $cursorId, int $processed, string $cursorKey = ''): array;

	public function ensureVerifiedPage(array $run): array;

	public function recoverLocked(int $runId, \Throwable $fault): array;
}
