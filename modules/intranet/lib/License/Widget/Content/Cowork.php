<?php

declare(strict_types=1);

namespace Bitrix\Intranet\License\Widget\Content;

use Bitrix\Intranet\User;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Loader;
use Bitrix\Vibecodeconnector\Public\Provider\AiLimits\AiLimitsWidgetProvider;
use Bitrix\Vibecodeconnector\Public\Service\EmbedScreenAvailability;

final class Cowork extends BaseContent
{
	public function getName(): string
	{
		return 'cowork';
	}

	public function getConfiguration(): array
	{
		if (!Loader::includeModule('vibecodeconnector'))
		{
			return [];
		}

		$user = new User();

		return [
			'personalAiLimits' => ServiceLocator::getInstance()->get(AiLimitsWidgetProvider::class)->personal()?->toArray(),
			'isAdminAvailable' => $user->isAdmin()
				&& !$user->isIntegrator()
				&& (new EmbedScreenAvailability())->isCoworkAdminAvailable($user->getId()),
		];
	}
}
