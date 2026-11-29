<?php

namespace Bitrix\BIConnector\Internal\Operation\Builder\Placement;

use Bitrix\BIConnector\Internal\Operation\Builder\Actor;
use Bitrix\Main\Result;

final class GetPlacementOptionsOperation
{
	private readonly PlacementOptions $options;

	public function __construct(?PlacementOptions $options = null)
	{
		$this->options = $options ?? new PlacementOptions();
	}

	public function execute(int $dashboardId, Actor $actor, ?int $contextGroupId = null): Result
	{
		return $this->options->options($dashboardId, $actor, $contextGroupId);
	}
}
