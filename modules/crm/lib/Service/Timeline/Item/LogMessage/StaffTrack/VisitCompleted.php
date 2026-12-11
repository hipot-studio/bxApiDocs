<?php

declare(strict_types=1);

namespace Bitrix\Crm\Service\Timeline\Item\LogMessage\StaffTrack;

final class VisitCompleted extends VisitLogMessage
{
	public function getType(): string
	{
		return 'StaffTrackVisitCompleted';
	}

	protected function getTitleCode(): string
	{
		return 'COMPLETED_TITLE';
	}

	protected function buildContentBlocks(): array
	{
		return array_filter([
			'result' => $this->createText($this->formatCompletionResult($this->getData()['result'] ?? null)),
		]);
	}
}
