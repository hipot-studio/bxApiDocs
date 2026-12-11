<?php

declare(strict_types=1);

namespace Bitrix\Crm\Service\Timeline\Item\LogMessage\StaffTrack;

final class VisitChanged extends VisitLogMessage
{
	public function getType(): string
	{
		return 'StaffTrackVisitChanged';
	}

	protected function getTitleCode(): string
	{
		return 'CHANGED_TITLE';
	}

	protected function buildContentBlocks(): array
	{
		$data = $this->getData();

		return array_filter([
			'address' => $this->createText($this->formatNewAddress($data['address'] ?? null)),
			'products' => empty($data['products']) ? null : $this->createText($this->getChangedProductsText()),
			'comment' => empty($data['comment']) ? null : $this->createText($this->getChangedCommentText()),
		]);
	}
}
