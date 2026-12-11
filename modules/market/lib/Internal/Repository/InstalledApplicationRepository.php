<?php

declare(strict_types=1);

namespace Bitrix\Market\Internal\Repository;

use Bitrix\Market\Internal\Entities\InstalledApplication;
use Bitrix\Market\Internal\Entities\InstalledApplicationCollection;
use Bitrix\Market\Internal\Entities\InstalledApplicationPage;
use Bitrix\Market\Internal\Integration\Rest\InstalledApplicationSource;

class InstalledApplicationRepository
{
	public function __construct(private readonly InstalledApplicationSource $source = new InstalledApplicationSource())
	{
	}

	public function findPage(
		?bool $active, ?bool $installed, ?array $codes, array $excludedCodes, int $page, int $pageSize,
	): InstalledApplicationPage
	{
		$result = $this->source->getListPage(
			active: $active, installed: $installed, codes: $codes, excludedCodes: $excludedCodes,
			page: $page, pageSize: $pageSize,
		);
		$collection = new InstalledApplicationCollection();
		foreach ($result['rows'] as $row)
		{
			$collection->add(new InstalledApplication($row));
		}

		return new InstalledApplicationPage($collection, $result['count'], $page, $pageSize);
	}

	public function count(?bool $active, ?bool $installed, ?array $codes, array $excludedCodes): int
	{
		return $this->source->getListCount(
			active: $active, installed: $installed, codes: $codes, excludedCodes: $excludedCodes,
		);
	}
}
