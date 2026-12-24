<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\RemoteMcp\Grid\Service;

use Bitrix\AiAssistant\RemoteMcp\Grid\Service\McpServer\Column\McpServerDataProvider;
use Bitrix\AiAssistant\RemoteMcp\Grid\Service\McpServer\Filter\McpServerFilterDataProvider;
use Bitrix\AiAssistant\RemoteMcp\Grid\Service\McpServer\Row\Action\McpServerActionDataProvider;
use Bitrix\AiAssistant\RemoteMcp\Grid\Service\McpServer\Row\Assembler\McpServerRowAssembler;
use Bitrix\AiAssistant\RemoteMcp\Grid\Provider\Params\McpServer\McpServerFilter;
use Bitrix\AiAssistant\RemoteMcp\Grid\Provider\Params\McpServer\McpServerParams;
use Bitrix\AiAssistant\RemoteMcp\Grid\Provider\Params\McpServer\McpServerSort;
use Bitrix\AiAssistant\RemoteMcp\Grid\Provider\Params\McpServer\McpServerSelect;
use Bitrix\Main\Filter\Filter;
use Bitrix\Main\Grid\Column\Columns;
use Bitrix\Main\Grid\Grid;
use Bitrix\Main\Grid\Pagination\PaginationFactory;
use Bitrix\Main\Grid\Row\Rows;
use Bitrix\Main\UI\PageNavigation;

/**
 * Grid for MCP servers with authorization information
 */
final class McpServerGrid extends Grid
{
	/**
	 * Create columns configuration
	 */
	protected function createColumns(): Columns
	{
		return new Columns(new McpServerDataProvider());
	}

	/**
	 * Create rows configuration
	 */
	protected function createRows(): Rows
	{
		return new Rows(
			new McpServerRowAssembler($this->getVisibleColumnsIds()),
			new McpServerActionDataProvider($this->getSettings()),
		);
	}

	/**
	 * Create filter configuration
	 */
	protected function createFilter(): ?Filter
	{
		return new Filter(
			$this->getId(),
			new McpServerFilterDataProvider($this->getId()),
		);
	}

	protected function createPagination(): ?PageNavigation
	{
		return (new PaginationFactory($this, $this->getPaginationStorage()))->create();
	}

	/**
	 * Get parameters for provider query
	 */
	public function getMcpServerParams(): McpServerParams
	{
		$nav = $this->getPagination();
		$pager = new PageNavigation($this->getId());
		
		if ($nav)
		{
			$pager->setPageSize($nav->getPageSize());
			$pager->setCurrentPage($nav->getCurrentPage());
		}

		$filterOptions = $this->getOrmFilter();
		$filter = new McpServerFilter([]);
		
		// Handle name search (can come from FIND quick search or NAME advanced filter)
		if (!empty($filterOptions['NAME']))
		{
			$filter->setName($filterOptions['NAME']);
		}
		
		if (isset($filterOptions['AUTH_TYPE']))
		{
			$filter->setAuthType($filterOptions['AUTH_TYPE']);
		}
		
		if (isset($filterOptions['SOURCE_TYPE']))
		{
			$filter->setSourceType($filterOptions['SOURCE_TYPE']);
		}
		
		if (isset($filterOptions['IS_ACTIVE']))
		{
			$filter->setIsActive((bool)$filterOptions['IS_ACTIVE']);
		}
		
		if (isset($filterOptions['IS_AUTHORIZED']))
		{
			$filter->setIsAuthorized((bool)$filterOptions['IS_AUTHORIZED']);
		}

		$sortOptions = $this->getOrmOrder();
		$sort = new McpServerSort($sortOptions ?: ['CREATED_AT' => 'DESC']);
		$select = new McpServerSelect(['*']);

		return new McpServerParams($pager, $filter, $sort, $select);
	}
}
