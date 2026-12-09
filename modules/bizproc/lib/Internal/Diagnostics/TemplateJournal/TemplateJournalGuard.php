<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Diagnostics\TemplateJournal;

use Bitrix\Bizproc\Public\Feature\Template\TemplateJournalFlag;
use Bitrix\Main\Config\Feature;

final class TemplateJournalGuard
{
	/**
	 * The flag is checked first, so the rights of the user are never read on a portal the page is off on.
	 */
	public function isOpen(): bool
	{
		if (!Feature::isEnabled(TemplateJournalFlag::class))
		{
			return false;
		}

		global $USER;
		if (!($USER instanceof \CUser) || !$USER->IsAuthorized())
		{
			return false;
		}

		return (new \CBPWorkflowTemplateUser(\CBPWorkflowTemplateUser::CurrentUser))->isAdmin();
	}
}
