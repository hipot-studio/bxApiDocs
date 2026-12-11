<?php

declare(strict_types=1);

namespace Bitrix\Crm\Service\Timeline\Item\LogMessage\StaffTrack;

final class VisitWindowChanged extends VisitLogMessage
{
	public function getType(): string
	{
		return 'StaffTrackVisitWindowChanged';
	}

	protected function getTitleCode(): string
	{
		return 'WINDOW_CHANGED_TITLE';
	}

	protected function buildContentBlocks(): array
	{
		$data = $this->getData();
		$from = is_array($data['from'] ?? null) ? $data['from'] : [];
		$to = is_array($data['to'] ?? null) ? $data['to'] : [];

		return array_filter([
			'windowChange' => $this->createValueChange(
				$this->formatWindow($from['from'] ?? null, $from['to'] ?? null),
				$this->formatWindow($to['from'] ?? null, $to['to'] ?? null),
			),
		]);
	}
}
