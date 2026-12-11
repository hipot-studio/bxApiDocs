<?php

namespace Bitrix\BIConnector\Internal\Services\TableLink;

use Bitrix\BIConnector\Internal\Services\RowRule\CatalogTableDescriptionLoader;
use Bitrix\BIConnector\Internal\Services\RowRule\TableDescriptionLoaderInterface;

/**
 * Loads the description of every table once for the life of the instance, an absent table included.
 */
final class MemoTableDescriptionLoader implements TableDescriptionLoaderInterface
{
	private readonly TableDescriptionLoaderInterface $loader;

	/** @var array<string, array|null> */
	private array $descriptions = [];

	public function __construct(?TableDescriptionLoaderInterface $loader = null)
	{
		$this->loader = $loader ?? new CatalogTableDescriptionLoader();
	}

	public function load(string $tableCode): ?array
	{
		if (!array_key_exists($tableCode, $this->descriptions))
		{
			$this->descriptions[$tableCode] = $this->loader->load($tableCode);
		}

		return $this->descriptions[$tableCode];
	}
}
