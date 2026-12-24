<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Guard;

use Bitrix\AiAssistant\Core\Im\ImBot;

class RegisterImBotMartaGuard implements Guard
{
	private bool $hasAccess;

	public function hasAccess(?int $userId = null): bool
	{
		if (!isset($this->hasAccess))
		{
			$this->hasAccess = ImBot::getAssistantBotId() > 0;
		}

		return $this->hasAccess;
	}
}
