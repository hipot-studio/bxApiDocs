<?php

declare(strict_types=1);

namespace Bitrix\Mail\Public\Features;

use Bitrix\Mail\Internal\Service\HistoryBackfill\AgentScheduler;
use Bitrix\Main\Config\Feature\AbstractFlag;

/**
 * Background processing of the mail history: search reindexing and conversation projection backfill.
 */
final class HistoryBackfillFeature extends AbstractFlag
{
	protected function onEnable(): void
	{
		(new AgentScheduler())->hurry();
	}
}
