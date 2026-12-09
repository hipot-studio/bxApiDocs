<?php

declare(strict_types=1);

namespace Bitrix\UI\Config\Feature;

use Bitrix\UI\Config\AbstractCopilotAgentRenamingFlag;

/** Enables agent renaming for portals in Belarus. */
final class CopilotAgentRenamingByFlag extends AbstractCopilotAgentRenamingFlag
{
	public function enabledByDefault(): bool
	{
		return false;
	}
}
