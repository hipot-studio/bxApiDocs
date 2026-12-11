<?php

declare(strict_types=1);

namespace Bitrix\Crm\Service\Timeline\Item\LogMessage\StaffTrack;

final class VisitMarked extends VisitLogMessage
{
	public function getType(): string
	{
		return 'StaffTrackVisitMarked';
	}

	protected function getTitleCode(): string
	{
		return 'MARKED_TITLE';
	}

	protected function buildContentBlocks(): array
	{
		$data = $this->getData();

		return array_filter([
			'status' => $this->createText($this->formatMarkStatus($data['status'] ?? null, $data['reason'] ?? null)),
		]);
	}
}
