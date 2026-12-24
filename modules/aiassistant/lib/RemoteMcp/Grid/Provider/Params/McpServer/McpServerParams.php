<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\RemoteMcp\Grid\Provider\Params\McpServer;

use Bitrix\Main\UI\PageNavigation;

/**
 * Parameters container for MCP server with auth data queries
 */
class McpServerParams
{
	public function __construct(
		private readonly PageNavigation $pager,
		private readonly ?McpServerFilter $filter = null,
		private readonly ?McpServerSort $sort = null,
		private readonly ?McpServerSelect $select = null,
	)
	{
	}

	public function getPager(): PageNavigation
	{
		return $this->pager;
	}

	public function getFilter(): ?McpServerFilter
	{
		return $this->filter;
	}

	public function getSort(): ?McpServerSort
	{
		return $this->sort;
	}

	public function getSelect(): ?McpServerSelect
	{
		return $this->select;
	}
}

