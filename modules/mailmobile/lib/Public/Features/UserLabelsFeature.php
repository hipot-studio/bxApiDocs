<?php

declare(strict_types=1);

namespace Bitrix\MailMobile\Public\Features;

use Bitrix\Mail\Public\Features;
use Bitrix\Main\Config\Feature;
use Bitrix\Main\Config\Feature\AbstractFlag;
use Bitrix\Main\Config\Feature\Context;
use Bitrix\Main\Loader;

/**
 * Mobile availability follows the user labels feature flag of the mail module.
 */
final class UserLabelsFeature extends AbstractFlag
{
	public function getRequirements(): array
	{
		return [
			static fn (Context $context): bool => Loader::includeModule('mail')
				&& class_exists(Features\UserLabelsFeature::class)
				&& Feature::isEnabled(Features\UserLabelsFeature::class, $context),
		];
	}

	public function enabledByDefault(): bool
	{
		return true;
	}
}
