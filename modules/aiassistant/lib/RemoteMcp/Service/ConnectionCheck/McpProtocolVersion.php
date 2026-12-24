<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\RemoteMcp\Service\ConnectionCheck;

final class McpProtocolVersion
{
	/**
	 * Source: modelcontextprotocol/python-sdk (mcp 1.27.0),
	 * src/mcp/shared/version.py SUPPORTED_PROTOCOL_VERSIONS.
	 */
	public const SUPPORTED = [
		'2024-11-05',
		'2025-03-26',
		'2025-06-18',
		'2025-11-25',
	];

	public const LATEST = '2025-11-25';
}
