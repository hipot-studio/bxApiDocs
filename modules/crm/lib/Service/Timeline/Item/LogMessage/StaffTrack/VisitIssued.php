<?php

declare(strict_types=1);

namespace Bitrix\Crm\Service\Timeline\Item\LogMessage\StaffTrack;

final class VisitIssued extends VisitLogMessage
{
	public function getType(): string
	{
		return 'StaffTrackVisitIssued';
	}

	protected function getTitleCode(): string
	{
		return 'ISSUED_TITLE';
	}

	protected function buildContentBlocks(): array
	{
		return array_filter([
			'driver' => $this->createText($this->formatUserName($this->getData()['driverId'] ?? null)),
		]);
	}
}
