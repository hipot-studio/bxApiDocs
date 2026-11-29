<?php

namespace Bitrix\Sign\Item\MyDocumentsGrid;

use Bitrix\Sign\Type\MyDocumentsGrid\Action;

class Row implements GridRow
{
	public function __construct(
		public int $id,
		public Document $document,
		public MemberCollection $members,
		public Member $myMemberInProcess,
		public RowFiles $files,
		public ?Action $action,
	) {}

	public function getGridId(): string
	{
		return (string)$this->id;
	}

	public function isBulkSelectable(): bool
	{
		return true;
	}
}
