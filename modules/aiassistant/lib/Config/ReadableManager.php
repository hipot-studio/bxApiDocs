<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Config;

interface ReadableManager
{
	public function getValue(string $code): mixed;
}
