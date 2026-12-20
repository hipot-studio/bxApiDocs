<?php

declare(strict_types=1);

namespace Bitrix\Mail\Public\Features;

use Bitrix\Mail\Helper\Config\InternalDraftCompatibility;
use Bitrix\Main\Config\Feature;
use Bitrix\Main\Config\Feature\AbstractFlag;
use Bitrix\Main\Config\Feature\Context;
use Bitrix\Main\ModuleManager;

final class ScheduledMessageFeature extends AbstractFlag
{
	public function enabledByDefault(): bool
	{
		return false;
	}

	public function getRequirements(): array
	{
		return [
			static fn(Context $context): bool => Feature::isEnabled(ComposeRedesignFeature::class, $context),
			static fn(Context $context): bool => Feature::isEnabled(InternalDraftsFeature::class, $context),
			static fn(Context $context): bool =>
				InternalDraftCompatibility::isMainVersionSupported(ModuleManager::getVersion('main')),
		];
	}
}
