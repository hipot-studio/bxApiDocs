<?php

namespace Bitrix\BIConnector\Internal\Operation\Builder\Placement;

/** Complete state is internal to the writer; only preview() may be returned to a client. */
final class PlacementPlan
{
	public function __construct(
		private readonly int $dashboardId,
		private readonly array $beforeGroupIds,
		private readonly array $afterGroupIds,
		private readonly array $beforeScopeCodes,
		private readonly array $afterScopeCodes,
		private readonly array $safePreview,
	)
	{
	}

	public function getDashboardId(): int
	{
		return $this->dashboardId;
	}

	public function getBeforeGroupIds(): array
	{
		return $this->beforeGroupIds;
	}

	public function getAfterGroupIds(): array
	{
		return $this->afterGroupIds;
	}

	public function getBeforeScopeCodes(): array
	{
		return $this->beforeScopeCodes;
	}

	public function getAfterScopeCodes(): array
	{
		return $this->afterScopeCodes;
	}

	public function groupsChanged(): bool
	{
		return $this->beforeGroupIds !== $this->afterGroupIds;
	}

	public function isChanged(): bool
	{
		return $this->groupsChanged() || $this->beforeScopeCodes !== $this->afterScopeCodes;
	}

	public function preview(): array
	{
		return $this->safePreview;
	}
}
