<?php

declare(strict_types=1);

namespace Bitrix\BizprocDesigner\Internal\Service\Activity;

use Bitrix\Bizproc\Activity\ActivityDescription;
use Bitrix\Bizproc\Activity\Enum\NodeBlockType;
use Bitrix\Bizproc\Internal\Service\Container as BizprocContainer;

/**
 * Single answer to "is the unified panel the surface serving this node", shared by every controller that
 * has to know it: the settings endpoints of the panel and the controls endpoint building the properties
 * map of a node.
 *
 * Stateless and deliberately left out of the container: there is no dependency worth substituting, and a
 * second place answering this question is exactly what the class exists to prevent.
 */
final class UnifiedPanelSurfaceAvailability
{
	/**
	 * The editor always serves the panel: the verdict of bizproc is asked with the editor gate open
	 * ({@see \Bitrix\Bizproc\Internal\Service\Activity\UnifiedPanelDescriptorProvider::isSurfaceAvailableForNode()}).
	 */
	public static function isAvailableForNode(string $activityCode, ActivityDescription $nodeDescription): bool
	{
		return BizprocContainer::instance()->getUnifiedPanelDescriptorProvider()->isSurfaceAvailableForNode(
			$activityCode,
			$nodeDescription,
			true,
		);
	}

	/**
	 * Whether the external condition block is offered to this node, and therefore whether the node may leave
	 * a condition property of its own out of the form it builds. Published in the properties map context.
	 *
	 * Neither half is the verdict on its own: the descriptor offers the block, the panel has to serve the node.
	 */
	public static function isConditionBlockAvailableForNode(
		string $activityCode,
		?ActivityDescription $nodeDescription,
	): bool
	{
		$nodeSettings = $nodeDescription?->getComplexActivitySettings();
		if ($nodeDescription === null || $nodeSettings === null)
		{
			return false;
		}

		// A node declaring no block composition falls back to the set bizproc offers by default, where the
		// condition block is available - the same reading the capability catalog publishes.
		$conditionOffered = $nodeSettings->availableBlocks?->isAvailable(NodeBlockType::CONDITION) ?? true;

		return $conditionOffered && self::isAvailableForNode($activityCode, $nodeDescription);
	}
}
