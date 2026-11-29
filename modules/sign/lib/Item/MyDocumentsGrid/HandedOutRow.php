<?php

namespace Bitrix\Sign\Item\MyDocumentsGrid;

use Bitrix\Main\Type\DateTime;

class HandedOutRow implements GridRow
{
	public function __construct(
		private readonly string $gridId,
		public readonly string $documentTitle,
		public readonly ?DateTime $dateIssued,
		public readonly Member $issuer,
		public readonly Member $recipient,
		public readonly ?string $downloadUrl,
	)
	{}

	public function getGridId(): string
	{
		return 'hand-out:' . $this->gridId;
	}

	public function isBulkSelectable(): bool
	{
		return false;
	}
}
