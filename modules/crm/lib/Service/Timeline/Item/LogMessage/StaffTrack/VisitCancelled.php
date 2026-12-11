<?php

declare(strict_types=1);

namespace Bitrix\Crm\Service\Timeline\Item\LogMessage\StaffTrack;

final class VisitCancelled extends VisitLogMessage
{
	public function getType(): string
	{
		return 'StaffTrackVisitCancelled';
	}

	protected function getTitleCode(): string
	{
		return 'CANCELLED_TITLE';
	}

	protected function buildContentBlocks(): array
	{
		return array_filter([
			'removedFromDate' => $this->createText($this->formatRemovedFromDate($this->getData()['date'] ?? null)),
		]);
	}
}
