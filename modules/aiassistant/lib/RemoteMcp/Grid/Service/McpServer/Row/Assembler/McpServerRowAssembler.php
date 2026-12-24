<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\RemoteMcp\Grid\Service\McpServer\Row\Assembler;

use Bitrix\AiAssistant\RemoteMcp\Grid\Service\McpServer\Row\Assembler\Field\AccessToFieldAssembler;
use Bitrix\AiAssistant\RemoteMcp\Grid\Service\McpServer\Row\Assembler\Field\ActionFieldAssembler;
use Bitrix\AiAssistant\RemoteMcp\Grid\Service\McpServer\Row\Assembler\Field\ConnectedByFieldAssembler;
use Bitrix\AiAssistant\RemoteMcp\Grid\Service\McpServer\Row\Assembler\Field\NameFieldAssembler;
use Bitrix\Main\Grid\Row\RowAssembler;

/**
 * Row assembler for MCP server grid according to Figma design
 */
class McpServerRowAssembler extends RowAssembler
{
	/**
	 * Prepare field assemblers
	 */
	protected function prepareFieldAssemblers(): array
	{
		return [
			new NameFieldAssembler(['name']),
			new AccessToFieldAssembler(['accessTo']),
			new ConnectedByFieldAssembler(['connectedBy']),
			new ActionFieldAssembler(['action'])
		];
	}
}

