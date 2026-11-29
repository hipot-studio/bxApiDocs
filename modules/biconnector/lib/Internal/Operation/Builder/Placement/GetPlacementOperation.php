<?php

namespace Bitrix\BIConnector\Internal\Operation\Builder\Placement;

use Bitrix\BIConnector\Internal\Operation\Builder\Actor;
use Bitrix\Main\Result;

final class GetPlacementOperation
{
	private readonly PlacementReader $reader;

	public function __construct(?PlacementReader $reader = null)
	{
		$this->reader = $reader ?? new PlacementReader();
	}

	public function execute(int $dashboardId, Actor $actor): Result
	{
		return $this->reader->read($dashboardId, $actor);
	}
}
