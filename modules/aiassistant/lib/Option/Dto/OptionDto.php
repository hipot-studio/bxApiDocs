<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Option\Dto;

use Bitrix\Main\Validation\Rule\InArray;

class OptionDto
{
	public function __construct(
		#[InArray(['Y', 'N'])]
		public readonly string $martaIsActivate,
		public readonly string $serviceUrl,
		public readonly string $jwksUrl,
		#[InArray(['Y', 'N'])]
		public readonly string $shouldUseLog,
		public readonly string $logPath,
		#[InArray(['Y', 'N'])]
		public readonly string $shouldUseCache,
		#[InArray(['Y', 'N'])]
		public readonly string $bitrixMCPEnabled,
		#[InArray(['Y', 'N'])]
		public readonly string $bitrixRemoteMCPEnabled,
		public readonly string $allowedSkillsJson = '',
	)
	{
	}
}
