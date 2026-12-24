<?php

declare(strict_types=1);

namespace Bitrix\Disk\Document\Vibeoffice\Open;

use Bitrix\Disk\Document\Models\DocumentSession;

/** This operation has already replaced a sealed reservation. */
final class ReplacementAdmission
{
	/** @param array{openId: string, reason: OpenReason}|null $refusal */
	public function __construct(
		public readonly DocumentSession $session,
		public readonly ?array $refusal = null,
	)
	{
	}
}
