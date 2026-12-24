<?php

declare(strict_types=1);

namespace Bitrix\Timeman\V2\Internal\Integration\AiAssistant\Mcp\ToolSet;

use Bitrix\AiAssistant\Definition\Dto\DefinitionMetadataDto;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Rest\V3\Mcp\ToolSet\RestToolSetProvider;

Loader::requireModule('aiassistant');
Loader::requireModule('rest');

final class ReportReadRestToolSet extends RestToolSetProvider
{
	public function getCode(): string
	{
		return 'timeman_rest_v3_report_read';
	}

	public function getMetadata(): DefinitionMetadataDto
	{
		return new DefinitionMetadataDto(
			(string)Loc::getMessage('TIMEMAN_MCP_REPORT_READ_NAME'),
			(string)Loc::getMessage('TIMEMAN_MCP_REPORT_READ_DESCRIPTION'),
		);
	}

	protected function getOwnerModuleId(): string
	{
		return 'timeman';
	}
}
