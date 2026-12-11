<?php

declare(strict_types=1);

namespace Bitrix\Crm\Service\Timeline\Item\LogMessage\StaffTrack;

final class VisitDateChanged extends VisitLogMessage
{
	public function getType(): string
	{
		return 'StaffTrackVisitDateChanged';
	}

	protected function getTitleCode(): string
	{
		return 'DATE_CHANGED_TITLE';
	}

	protected function buildContentBlocks(): array
	{
		$data = $this->getData();

		return array_filter([
			'dateChange' => $this->createValueChange(
				$this->formatDate($data['from'] ?? null),
				$this->formatDate($data['to'] ?? null),
			),
		]);
	}
}
