<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Definition\Tool\Contract;

interface ToolInterface
{
	public function getName(): string;
	public function getDescription(): string;
	public function getInputSchema(): array;
}