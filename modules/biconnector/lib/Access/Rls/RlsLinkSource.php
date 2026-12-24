<?php

namespace Bitrix\BIConnector\Access\Rls;

use Bitrix\BIConnector\Internal\Entity\TableLink;
use Bitrix\BIConnector\Internal\Repository\TableLinkRepository;

/**
 * Links between table rows for one computation of the row condition: the links are read once, on the first
 * question, and a failure to read them is given to every question.
 */
class RlsLinkSource
{
	private readonly TableLinkRepository $repository;

	/** @var array<string, TableLink>|null */
	private ?array $links = null;
	private ?\Throwable $failure = null;

	public function __construct(?TableLinkRepository $repository = null)
	{
		$this->repository = $repository ?? new TableLinkRepository();
	}

	/**
	 * @param string $tableCode
	 *
	 * @return TableLink|null The link of the table to its parent.
	 *
	 * @throws \Throwable When the links cannot be read.
	 */
	public function findLink(string $tableCode): ?TableLink
	{
		return $this->getLinks()[$tableCode] ?? null;
	}

	/**
	 * @return array<string, TableLink>
	 */
	private function getLinks(): array
	{
		if ($this->failure !== null)
		{
			throw $this->failure;
		}

		if ($this->links === null)
		{
			try
			{
				$links = [];
				foreach ($this->repository->findAll() as $link)
				{
					$links[$link->getTableCode()] = $link;
				}
				$this->links = $links;
			}
			catch (\Throwable $exception)
			{
				$this->failure = $exception;

				throw $exception;
			}
		}

		return $this->links;
	}
}
