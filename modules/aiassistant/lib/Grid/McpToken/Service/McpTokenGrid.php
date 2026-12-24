<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Grid\McpToken\Service;

use Bitrix\AiAssistant\Grid\McpToken\Column\McpTokenDataProvider;
use Bitrix\AiAssistant\Grid\McpToken\Filter\McpTokenFilterDataProvider;
use Bitrix\AiAssistant\Grid\McpToken\Row\Action\McpTokenActionDataProvider;
use Bitrix\AiAssistant\Grid\McpToken\Row\Assembler\McpTokenRowAssembler;
use Bitrix\Main\Filter\Filter;
use Bitrix\Main\Grid\Column\Columns;
use Bitrix\Main\Grid\Grid;
use Bitrix\Main\Grid\Pagination\PaginationFactory;
use Bitrix\Main\Grid\Row\Rows;
use Bitrix\Main\UI\PageNavigation;

final class McpTokenGrid extends Grid
{
	protected function createColumns(): Columns
	{
		return new Columns(new McpTokenDataProvider());
	}

	protected function createRows(): Rows
	{
		return new Rows(
			new McpTokenRowAssembler($this->getVisibleColumnsIds()),
			new McpTokenActionDataProvider($this->getSettings()),
		);
	}

	protected function createFilter(): ?Filter
	{
		return new Filter($this->getId(), new McpTokenFilterDataProvider($this->getId()));
	}

	protected function createPagination(): ?PageNavigation
	{
		return (new PaginationFactory($this, $this->getPaginationStorage()))->create();
	}

	protected function getDefaultSorting(): array
	{
		return ['sort' => ['CREATED_AT' => 'DESC']];
	}
}
