<?php

declare(strict_types=1);

namespace Bitrix\Im\V2\Integration\UI\EntitySelector;

class RecentItemWriteException extends \RuntimeException
{
	private SearchError $searchError;

	public function __construct(SearchError $searchError, ?\Throwable $previous = null)
	{
		parent::__construct($searchError->getMessage(), 0, $previous);
		$this->searchError = $searchError;
	}

	public function getSearchError(): SearchError
	{
		return $this->searchError;
	}
}
