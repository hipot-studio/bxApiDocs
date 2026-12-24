<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\RemoteMcp\Grid\Provider\Params\McpServer;

/**
 * Filter for MCP server with auth queries
 */
class McpServerFilter
{
	private array $filters;

	public function __construct(array $filters = [])
	{
		$this->filters = $filters;
	}

	/**
	 * Prepare filter conditions
	 */
	public function prepareFilter(): array
	{
		return $this->filters;
	}

	/**
	 * Set filter by name
	 */
	public function setName(string $name): self
	{
		$this->filters['name'] = $name;
		return $this;
	}

	/**
	 * Set filter by auth type
	 */
	public function setAuthType(string $authType): self
	{
		$this->filters['authType'] = $authType;
		return $this;
	}

	/**
	 * Set filter by source type
	 */
	public function setSourceType(string $sourceType): self
	{
		$this->filters['sourceType'] = $sourceType;
		return $this;
	}

	/**
	 * Set filter by active status
	 */
	public function setIsActive(bool $isActive): self
	{
		$this->filters['isActive'] = $isActive;
		return $this;
	}

	/**
	 * Set filter by authorization status
	 */
	public function setIsAuthorized(?bool $isAuthorized): self
	{
		if ($isAuthorized !== null) {
			$this->filters['isAuthorized'] = $isAuthorized;
		}
		return $this;
	}

	public function setAgentMode(bool $agentMode): self
	{
		$this->filters['agentMode'] = $agentMode;
		return $this;
	}

	public function setIds(array $ids): self
	{
		$this->filters['ids'] = $ids;
		return $this;
	}

	public function setAuthIds(array $ids): self
	{
		$this->filters['authIds'] = $ids;
		return $this;
	}
}

