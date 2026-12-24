<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Integration\AiAssistant\Mcp\ToolSet;

use Bitrix\AiAssistant\Definition\Dto\DefinitionMetadataDto;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Rest\V3\Mcp\ToolSet\RestToolSetProvider;

Loader::requireModule('aiassistant');
Loader::requireModule('rest');

final class CheckInReadRestToolSet extends RestToolSetProvider
{
	public const CODE = 'stafftrack_rest_v3_checkin_read';

	public function getCode(): string
	{
		return self::CODE;
	}

	public function getMetadata(): DefinitionMetadataDto
	{
		return new DefinitionMetadataDto(
			(string)Loc::getMessage('STAFFTRACK_MCP_CHECK_IN_READ_NAME'),
			(string)Loc::getMessage('STAFFTRACK_MCP_CHECK_IN_READ_DESCRIPTION'),
		);
	}

	protected function getOwnerModuleId(): string
	{
		return 'stafftrack';
	}
}
