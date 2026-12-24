<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Guard;

use Bitrix\Main\Config\Option;

class ActiveAiAssistantGuard implements Guard
{
	private bool $hasAccess;

	public function hasAccess(?int $userId = null): bool
	{
		if (!isset($this->hasAccess))
		{
			// The box profile ships only MCP: Marta stays off there even if an earlier form activated it.
			$this->hasAccess = Option::get('aiassistant', 'box_profile_installed', 'N') !== 'Y'
				&& Option::get('aiassistant', 'marta_is_activate', 'Y') !== 'N';
		}

		return $this->hasAccess;
	}
}
