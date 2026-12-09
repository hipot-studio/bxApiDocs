<?php

declare(strict_types=1);

namespace Bitrix\BizprocDesigner\Internal\Service\Activity;

use Bitrix\Bizproc\Activity\Dto\Complex\AvailableBlock;
use Bitrix\Bizproc\Activity\Dto\Complex\BlockAvailability;
use Bitrix\Bizproc\Activity\Enum\NodeBlockType;
use Bitrix\BizprocDesigner\Internal\Config\Feature;

final class NodeLoopAvailability
{
	public function hideLoopUntilRolledOut(BlockAvailability $availableBlocks): BlockAvailability
	{
		$loop = $availableBlocks->get(NodeBlockType::LOOP);
		if ($loop === null || !$loop->available || Feature::instance()->isNodeLoopAvailable())
		{
			return $availableBlocks;
		}

		return BlockAvailability::fromArrayData($availableBlocks->toArray())->set(
			NodeBlockType::LOOP,
			new AvailableBlock(available: false, constraints: $loop->constraints),
		);
	}
}
