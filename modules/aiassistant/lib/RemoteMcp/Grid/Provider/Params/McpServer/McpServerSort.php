<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\RemoteMcp\Grid\Provider\Params\McpServer;

/**
 * Sort parameters for MCP server with auth queries
 */
class McpServerSort
{
	private array $sort;

	public function __construct(array $sort = [])
	{
		$this->sort = $sort;
	}

	/**
	 * Get sort array
	 */
	public function getSort(): array
	{
		return $this->sort;
	}

	/**
	 * Set sort by field
	 */
	public function setSort(string $field, string $direction = 'ASC'): self
	{
		$this->sort = [$field => $direction];
		return $this;
	}

	/**
	 * Add sort by field
	 */
	public function addSort(string $field, string $direction = 'ASC'): self
	{
		$this->sort[$field] = $direction;
		return $this;
	}
}

