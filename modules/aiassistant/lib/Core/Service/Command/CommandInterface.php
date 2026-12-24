<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Service\Command;

interface CommandInterface
{
	public function exec(): void;
}
