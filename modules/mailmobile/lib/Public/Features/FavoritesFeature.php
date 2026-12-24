<?php

declare(strict_types=1);

namespace Bitrix\MailMobile\Public\Features;

use Bitrix\Mail\Helper\Config;
use Bitrix\Mail\Public\Service\Message\FavoriteFolderScopeService;
use Bitrix\Main\Config\Feature\AbstractFlag;
use Bitrix\Main\Config\Feature\Context;
use Bitrix\Main\Loader;

/**
 * The favorites section and the star follow the folder scopes of the mail module, so the feature needs a mail
 * module that publishes them: with an older one the feature stays off.
 */
final class FavoritesFeature extends AbstractFlag
{
	/**
	 * @param string $scopeServiceClass The public service of the folder scopes; replaced by tests only.
	 */
	public function __construct(
		private readonly string $scopeServiceClass = FavoriteFolderScopeService::class,
	)
	{
	}

	public function getRequirements(): array
	{
		return [
			fn (Context $context): bool => Loader::includeModule('mail')
				&& class_exists($this->scopeServiceClass)
				&& Config\Feature::isMailListImprovementsAvailable(),
		];
	}

	public function enabledByDefault(): bool
	{
		return true;
	}
}
