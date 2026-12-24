<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Config;

interface WritableManager
{
	public function setValue(string $code, mixed $value): void;
}
