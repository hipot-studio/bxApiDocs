<?php

declare(strict_types=1);

namespace Bitrix\Crm\Service\Timeline\Item\LogMessage\StaffTrack;

final class VisitRestored extends VisitLogMessage
{
	public function getType(): string
	{
		return 'StaffTrackVisitRestored';
	}

	protected function getTitleCode(): string
	{
		return 'RESTORED_TITLE';
	}

	protected function buildContentBlocks(): array
	{
		$data = $this->getData();

		return array_filter([
			'dateTime' => $this->createText(
				$this->formatDateAndWindow(
					$data['date'] ?? null,
					$data['windowFrom'] ?? null,
					$data['windowTo'] ?? null,
				),
			),
		]);
	}
}
