<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\RemoteMcp\Grid\Provider\Params\McpServer;

/**
 * Select fields for MCP server with auth queries
 */
class McpServerSelect
{
	private array $select = [];

	public function __construct(array $select = ['*'])
	{
		$this->select = $select;
	}

	/**
	 * Get select array
	 */
	public function getSelect(): array
	{
		return $this->select;
	}

	/**
	 * Set select fields
	 */
	public function setSelect(array $select): self
	{
		$this->select = $select;
		return $this;
	}

	/**
	 * Add select field
	 */
	public function addSelect(string $field): self
	{
		$this->select[] = $field;
		return $this;
	}
}

