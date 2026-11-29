<?php

declare(strict_types=1);

namespace Bitrix\Disk\Document\Vibeoffice\Clients;

use Bitrix\Main\Result;

interface RevokeDeadlineClientInterface
{
	/**
	 * A supplied monotonic deadline bounds the complete request.
	 * With confirmation enabled, success carries the validated acknowledgement for HTTP 200,
	 * or empty data for HTTP 204.
	 */
	public function revokeGrant(
		string $docKey,
		string $userId,
		?float $deadline = null,
		bool $confirmationIfAvailable = false,
	): Result;
}
