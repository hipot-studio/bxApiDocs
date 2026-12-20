<?php

declare(strict_types=1);

namespace Bitrix\Intranet\User\Widget\Content\Tool;

use Bitrix\Intranet\User;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Vibecodeconnector\Public\Service\CoworkProfileEntryService;

class Cowork extends BaseTool
{
	public static function isAvailable(User $user): bool
	{
		return self::isEnabledFor($user) && self::getLinks($user) !== [];
	}

	public static function isEnabledFor(User $user): bool
	{
		try
		{
			return $user->isIntranet()
				&& Loader::includeModule('vibecodeconnector')
				&& class_exists(CoworkProfileEntryService::class)
				&& method_exists(CoworkProfileEntryService::class, 'isEnabled')
				&& method_exists(CoworkProfileEntryService::class, 'getLinks')
				&& (new CoworkProfileEntryService())->isEnabled()
			;
		}
		catch (\Throwable)
		{
			return false;
		}
	}

	private static function getLinks(User $user): array
	{
		static $linksByUser;
		$linksByUser ??= new \WeakMap();

		try
		{
			return $linksByUser[$user] ??= (new CoworkProfileEntryService())->getLinks();
		}
		catch (\Throwable)
		{
			return [];
		}
	}

	public function getConfiguration(): array
	{
		$links = self::getLinks($this->user);
		if ($links === [])
		{
			return [];
		}

		return [
			'title' => Loc::getMessage('INTRANET_USER_WIDGET_CONTENT_TOOL_COWORK_TITLE'),
			'loginUrl' => $links['loginUrl'],
			'downloadUrl' => $links['downloadUrl'],
		];
	}

	public function getName(): string
	{
		return 'cowork';
	}
}
