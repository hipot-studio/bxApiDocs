<?php

declare(strict_types=1);

namespace Bitrix\Market\Internal\Entities;

final class InstalledApplicationPage
{
	public function __construct(
		private readonly InstalledApplicationCollection $applications,
		private readonly int $count,
		private readonly int $currentPage,
		private readonly int $pageSize = 20,
	)
	{
		if ($count < 0 || $currentPage < 1 || $pageSize < 1)
		{
			throw new \InvalidArgumentException('Invalid installed application page.');
		}
	}

	public function getApplications(): InstalledApplicationCollection
	{
		return $this->applications;
	}

	public function getCount(): int
	{
		return $this->count;
	}

	public function getCurrentPage(): int
	{
		return $this->currentPage;
	}

	public function getPages(): int
	{
		return (int)ceil($this->count / $this->pageSize);
	}
}
