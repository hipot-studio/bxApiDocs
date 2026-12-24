<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\RemoteMcp\Enum;

/**
 * Match MCP INTERNAL_CODE and translation keys for hint messages
 */
enum McpServerInternalCode: string
{
	case Bitrix1c     = 'BITRIX_1C';
	case BitrixGmail  = 'BITRIX_GMAIL';
	case BitrixGdrive = 'BITRIX_GDRIVE';
	case BitrixKontur = 'BITRIX_KONTUR';
	case BitrixSmartway = 'BITRIX_SMARTWAY';

	public function getHintCodes(): array
	{
		return match ($this)
		{
			self::Bitrix1c => [
				'welcome' => 'AIASSISTANT_MCP_HINT_BITRIX_1C_WELCOME',
				'buttons' => [
					'AIASSISTANT_MCP_HINT_BITRIX_1C_SALES',
					'AIASSISTANT_MCP_HINT_BITRIX_1C_DEBTORS',
					'AIASSISTANT_MCP_HINT_BITRIX_1C_TOMORROW',
				],
			],
			self::BitrixGmail => [
				'welcome' => 'AIASSISTANT_MCP_HINT_BITRIX_GMAIL_WELCOME',
				'buttons' => [
					'AIASSISTANT_MCP_HINT_BITRIX_GMAIL_FIND',
					'AIASSISTANT_MCP_HINT_BITRIX_GMAIL_REPLY',
					'AIASSISTANT_MCP_HINT_BITRIX_GMAIL_UNREAD',
				],
			],
			self::BitrixGdrive => [
				'welcome' => 'AIASSISTANT_MCP_HINT_BITRIX_GDRIVE_WELCOME',
				'buttons' => [
					'AIASSISTANT_MCP_HINT_BITRIX_GDRIVE_FIND',
					'AIASSISTANT_MCP_HINT_BITRIX_GDRIVE_LAST',
					'AIASSISTANT_MCP_HINT_BITRIX_GDRIVE_ANALYZE',
				],
			],
			self::BitrixKontur => [
				'welcome' => 'AIASSISTANT_MCP_HINT_BITRIX_KONTUR_WELCOME',
				'buttons' => [
					'AIASSISTANT_MCP_HINT_BITRIX_KONTUR_FIND',
					'AIASSISTANT_MCP_HINT_BITRIX_KONTUR_RATE',
					'AIASSISTANT_MCP_HINT_BITRIX_KONTUR_STAT',
				],
			],
			self::BitrixSmartway => [],
		};
	}
}
