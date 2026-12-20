<?php

declare(strict_types=1);

namespace Bitrix\Disk\Document\Vibeoffice\Clients;

use Bitrix\Main\Result;

interface RetainedRetirementClientInterface
{
	public function isTrustedTransport(): bool;

	public function getRetirementReadiness(string $docKey, float $deadline): Result;

	/** The platform has fenced this key and pinned the retained deliveries named by the receipt. */
	public function retireRetained(string $docKey, float $deadline): Result;
}
