<?php

namespace Bitrix\BIConnector\Internal\Operation\Builder\Placement;

use Bitrix\BIConnector\Internal\Operation\Builder\Actor;
use Bitrix\Main\Result;
use Bitrix\BIConnector\Internal\Operation\Builder\FailureCode;
use Bitrix\BIConnector\Internal\Operation\Builder\Refusal;

final class GetPlacementOptionsOperation
{
	private readonly PlacementOptions $options;

	public function __construct(?PlacementOptions $options = null)
	{
		$this->options = $options ?? new PlacementOptions();
	}

	public function execute(?int $dashboardId, Actor $actor, ?int $contextGroupId = null): Result
	{
		if ($dashboardId === null && $contextGroupId !== null)
		{
			return Refusal::error(FailureCode::InvalidArgument, 'contextGroupId requires dashboardId.');
		}

		return $this->options->options($dashboardId, $actor, $contextGroupId);
	}
}
