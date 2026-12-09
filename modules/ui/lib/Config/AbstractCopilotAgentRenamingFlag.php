<?php

declare(strict_types=1);

namespace Bitrix\UI\Config;

use Bitrix\Main\Config\Feature\AbstractFlag;
use Bitrix\Main\Event;

abstract class AbstractCopilotAgentRenamingFlag extends AbstractFlag
{
	protected function onEnable(): void
	{
		$this->notifyNameChanged(true);
	}

	protected function onDisable(): void
	{
		$this->notifyNameChanged(false);
	}

	private function notifyNameChanged(bool $enabled): void
	{
		(new Event('ui', 'onCopilotAgentNameChanged', [
			'flag' => $this->getCode(),
			'enabled' => $enabled,
		]))->send();
	}
}
