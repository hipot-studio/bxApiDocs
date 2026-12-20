<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Integration\Bizproc;

use Bitrix\Bizproc\Activity\ActivityDescription;
use Bitrix\Bizproc\Public\Activity\Interface\NodeFailureReporter;
use Bitrix\Bizproc\Public\Activity\Interface\NonTransferablePropertiesProvider;
use Bitrix\Bizproc\Public\Activity\Interface\TriggerSelectionKeyProvider;
use Bitrix\Bizproc\Public\Activity\Mixins\NodeFailureReporting;
use Bitrix\Main\Loader;

/**
 * The node and the trigger of the apps rely on bizproc symbols missing in its older versions.
 * Without bizproc there is nothing to break, so the nodes count as supported.
 * A new dependency of the node or the trigger on bizproc must be added to this check.
 */
class NodeSupport
{
	public function isAvailable(): bool
	{
		if (!Loader::includeModule('bizproc'))
		{
			return true;
		}

		return interface_exists(NonTransferablePropertiesProvider::class)
			&& interface_exists(TriggerSelectionKeyProvider::class)
			&& interface_exists(NodeFailureReporter::class)
			&& trait_exists(NodeFailureReporting::class)
			&& method_exists(ActivityDescription::class, 'setNodeFailureReporter')
		;
	}
}
