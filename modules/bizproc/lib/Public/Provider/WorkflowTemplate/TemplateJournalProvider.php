<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Provider\WorkflowTemplate;

use Bitrix\Bizproc\Internal\Diagnostics\TemplateJournal\TemplateJournalGuard;

final class TemplateJournalProvider
{
	/** The request parameter of an entry from the product: the journal is read already sampled. */
	public const ENTRY_PARAM = 'journal_entry';
	public const PAGE_PATH = '/bitrix/components/bitrix/bizproc.diagnostics.template.journal/slider.php';

	/**
	 * @return string|null null - the journal page would not let the current user in
	 */
	public function getEntryUrl(int $templateId): ?string
	{
		if ($templateId <= 0 || !(new TemplateJournalGuard())->isOpen())
		{
			return null;
		}

		return self::PAGE_PATH . '?TEMPLATE_ID=' . $templateId;
	}
}
