<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Service\Reminder\Recurrence;

final class Occurrence
{
	public function __construct(
		public readonly int $ordinal,
		public readonly int $originalTs,
		public readonly int $effectiveTs,
		public readonly bool $isException = false,
	)
	{
	}

	public function toArray(int $reminderId): array
	{
		return [
			'occurrenceId' => OccurrenceId::generate($reminderId, $this->originalTs),
			'originalTs' => $this->originalTs,
			'effectiveTs' => $this->effectiveTs,
			'isException' => $this->isException,
		];
	}
}
