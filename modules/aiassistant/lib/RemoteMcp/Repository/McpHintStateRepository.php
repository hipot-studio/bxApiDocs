<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\RemoteMcp\Repository;

use CUserOptions;

class McpHintStateRepository
{
	private const OPTION_CATEGORY = 'aiassistant';
	private const OPTION_NAME_PREFIX = 'mcp_hint_shown_';
	private const OPTION_YES = 'Y';
	private const OPTION_NO = 'N';

	public function isShown(int $userId, int $authId): bool
	{
		$value = CUserOptions::GetOption(
			self::OPTION_CATEGORY,
			$this->getOptionName($authId),
			self::OPTION_NO,
			$userId,
		);

		return $value === self::OPTION_YES;
	}

	public function markShown(int $userId, int $authId): void
	{
		CUserOptions::SetOption(
			self::OPTION_CATEGORY,
			$this->getOptionName($authId),
			self::OPTION_YES,
			false,
			$userId,
		);
	}

	private function getOptionName(int $authId): string
	{
		return self::OPTION_NAME_PREFIX . $authId;
	}
}
