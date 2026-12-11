<?php

declare(strict_types=1);

namespace Bitrix\Crm\Integration\UI\RichTextFile\Disk;

use Closure;
use RuntimeException;

final class DiskValueCommitResult
{
	private bool $rolledBack = false;

	/** @param list<string> $values @param list<int> $attachedIds */
	public function __construct(
		public readonly array $values,
		public readonly array $attachedIds,
		private readonly Closure $detach,
	)
	{
	}

	public function rollback(): void
	{
		if ($this->rolledBack)
		{
			return;
		}

		foreach (array_reverse($this->attachedIds) as $attachedId)
		{
			if (($this->detach)($attachedId) !== true)
			{
				throw new RuntimeException('Could not detach a newly created CRM file binding.');
			}
		}
		$this->rolledBack = true;
	}
}
