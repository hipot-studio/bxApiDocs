<?php

declare(strict_types=1);

namespace Bitrix\Crm\Service\Timeline\Item\LogMessage\StaffTrack;

final class VisitCreated extends VisitLogMessage
{
	public function getType(): string
	{
		return 'StaffTrackVisitCreated';
	}

	protected function getTitleCode(): string
	{
		return 'CREATED_TITLE';
	}

	/**
	 * The date and the window the visit was created on come with the event: it may be sent after the visit is
	 * moved, with the snapshot of the moved visit. An entry of an event without them shows the ones of the snapshot.
	 */
	protected function buildContentBlocks(): array
	{
		$data = $this->getData();
		$values = array_key_exists('date', $data) ? $data : $this->getSnapshot();

		return array_filter([
			'dateTime' => $this->createText(
				$this->formatDateAndWindow(
					$values['date'] ?? null,
					$values['windowFrom'] ?? null,
					$values['windowTo'] ?? null,
				),
			),
		]);
	}
}
