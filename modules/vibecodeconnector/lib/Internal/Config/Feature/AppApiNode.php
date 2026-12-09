<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Config\Feature;

use Bitrix\Bizproc\Activity\ActivityDescription;
use Bitrix\Bizproc\Public\Activity\Interface\NodeFailureReporter;
use Bitrix\Bizproc\Public\Activity\Interface\NonTransferablePropertiesProvider;
use Bitrix\Bizproc\Public\Activity\Interface\TriggerSelectionKeyProvider;
use Bitrix\Bizproc\Public\Activity\Mixins\NodeFailureReporting;
use Bitrix\Main\Config\Feature\AbstractFlag;
use Bitrix\Main\Loader;

final class AppApiNode extends AbstractFlag
{
	public function enabledByDefault(): bool
	{
		return false;
	}

	public function getRequirements(): array
	{
		return [
			static fn (): bool => !Loader::includeModule('bizproc') || self::isProvidedByBizproc(),
		];
	}

	public static function isProvidedByBizproc(): bool
	{
		return Loader::includeModule('bizproc')
			&& interface_exists(NonTransferablePropertiesProvider::class)
			&& interface_exists(TriggerSelectionKeyProvider::class)
			&& interface_exists(NodeFailureReporter::class)
			&& trait_exists(NodeFailureReporting::class)
			&& method_exists(ActivityDescription::class, 'setNodeFailureReporter')
		;
	}
}
