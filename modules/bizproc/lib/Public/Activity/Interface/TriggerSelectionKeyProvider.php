<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Activity\Interface;

/**
 * A trigger that is started only by the events naming its key, see \Bitrix\Bizproc\Starter\Starter::addEvent().
 */
interface TriggerSelectionKeyProvider
{
	public function getSelectionKey(): ?string;
}
