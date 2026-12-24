<?php

declare(strict_types=1);

namespace Bitrix\Disk\Document\Vibeoffice\Open;

final class OpenDecision
{
	public function __construct(
		public readonly OpenOutcome $outcome,
		public readonly OpenReason $reason,
		public readonly ?StubKind $stubKind = null,
		public readonly ?OpenDefect $defect = null,
		public readonly bool $viewPermanent = false,
		public readonly int $retryAfterMs = 0,
	)
	{
	}
}
