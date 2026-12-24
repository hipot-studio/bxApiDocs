<?php

namespace Bitrix\Mail\Public\Service;

use Bitrix\Mail\MailboxTable;

final class MailboxExistenceService
{
	public function exists(int $mailboxId): bool
	{
		return $mailboxId > 0 && (bool)MailboxTable::query()->setSelect(['ID'])->where('ID', $mailboxId)->fetch();
	}
}
