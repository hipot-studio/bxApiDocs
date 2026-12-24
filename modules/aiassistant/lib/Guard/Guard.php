<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Guard;

interface Guard
{
	public function hasAccess(?int $userId = null): bool;
}
