<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Service\Catalog\Delete;

use Bitrix\Vibecodeconnector\Internal\Entity\Catalog\CatalogItem;
use Bitrix\Vibecodeconnector\Internal\Service\Catalog\NewApps\NewAppsCountInvalidator;
use Bitrix\Vibecodeconnector\Internal\Service\Catalog\Writer\EntryWriter;

final class CatalogItemLocalRemover
{
	public function __construct(
		private readonly EntryWriter $writer = new EntryWriter(),
		private readonly NewAppsCountInvalidator $newAppsCountInvalidator = new NewAppsCountInvalidator(),
	)
	{
	}

	public function remove(CatalogItem $item): void
	{
		$this->writer->delete($item);
		$this->newAppsCountInvalidator->forgetAllFor($item);
	}
}
