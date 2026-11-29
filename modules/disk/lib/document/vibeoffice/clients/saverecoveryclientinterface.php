<?php

declare(strict_types=1);

namespace Bitrix\Disk\Document\Vibeoffice\Clients;

use Bitrix\Main\Result;

interface SaveRecoveryClientInterface
{
	public function isTrustedTransport(): bool;

	public function getSaveRecovery(string $docKey, float $deadline): Result;

	public function scheduleSaveRecovery(string $docKey, array $recovery, float $deadline): Result;

	public function getSaveRecoveryCopy(string $docKey, array $recovery, float $deadline): Result;

	public function preserveSaveRecoveryCopy(string $docKey, array $receipt, float $deadline): Result;
}
