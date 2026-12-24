<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\Trigger\Messenger\Entity;

use Bitrix\Main\Messenger\Entity\AbstractMessage;

class ScheduledTriggerMessage extends AbstractMessage
{
	public function __construct(
		public readonly int $templateId,
		public readonly string $triggerName,
		public readonly ?string $scheduledAt,
		// unix time of the slot the runner sends a schedule that spreads its start for, marks the start to be paced;
		// null for any other schedule and for an older message
		public readonly ?int $spreadSlot = null,
	)
	{
	}

	public function jsonSerialize(): array
	{
		return [
			'templateId' => $this->templateId,
			'triggerName' => $this->triggerName,
			'scheduledAt' => $this->scheduledAt,
			'spreadSlot' => $this->spreadSlot,
		];
	}
}
