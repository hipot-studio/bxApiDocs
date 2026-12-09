<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Provider;

use Bitrix\Bizproc\Internal\Config\WorkflowObserversFeature;
use Bitrix\Bizproc\Internal\Service\WorkflowObserver\ObserverStorage;
use Bitrix\Main\DI\ServiceLocator;

/**
 * Reads the observers of a process; the right is not checked.
 */
class WorkflowObserverProvider
{
	/**
	 * @return list<int> an empty list for an empty or missing process and while the feature flag of the observers
	 *     API is disabled
	 */
	public function getUserIds(string $workflowId): array
	{
		if (!WorkflowObserversFeature::isEnabled() || trim($workflowId) === '')
		{
			return [];
		}

		/** @var ObserverStorage $storage */
		$storage = ServiceLocator::getInstance()->get(ObserverStorage::SERVICE_ID);

		return $storage->getUserIds($workflowId);
	}
}
