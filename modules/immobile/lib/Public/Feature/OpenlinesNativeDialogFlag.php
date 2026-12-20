<?php

declare(strict_types=1);

namespace Bitrix\ImMobile\Public\Feature;

use Bitrix\ImMobile\Settings;
use Bitrix\Main\Config\Feature\AbstractFlag;
use Bitrix\Main\Loader;

/**
 * Native chat of an open line in the mobile messenger instead of the web chat page. Off by default.
 *
 * The requirements hold what the native chat cannot work without, so an explicit enable does not
 * open it on a portal that lacks them:
 * - imopenlines declares its own loadInContext action: imopenlines and immobile ship apart, and the
 *   im chat controller the imopenlines one extends declares an action with the same name;
 * - the Lines tab of the messenger v2: without it the open lines stay in the legacy list.
 */
final class OpenlinesNativeDialogFlag extends AbstractFlag
{
	/** @var array<string, bool> */
	private static array $isLoadInContextDeclared = [];

	/**
	 * @param class-string $openlineChatControllerClass
	 */
	public function __construct(
		private readonly string $openlineChatControllerClass = \Bitrix\ImOpenLines\V2\Controller\Chat::class,
	)
	{
	}

	public function getRequirements(): array
	{
		return [
			$this->isLoadInContextDeclaredByImOpenLines(...),
			Settings::isOpenlinesInMessengerV2Available(...),
		];
	}

	private function isLoadInContextDeclaredByImOpenLines(): bool
	{
		// Requirements are not cached by the feature manager, and the flag is read on every start of the app
		return self::$isLoadInContextDeclared[$this->openlineChatControllerClass]
			??= $this->probeLoadInContextDeclaration()
		;
	}

	private function probeLoadInContextDeclaration(): bool
	{
		if (!Loader::includeModule('imopenlines'))
		{
			return false;
		}

		$controllerClass = $this->openlineChatControllerClass;
		if (!method_exists($controllerClass, 'loadInContextAction'))
		{
			return false;
		}

		$declaringClass = (new \ReflectionMethod($controllerClass, 'loadInContextAction'))->class;

		return $declaringClass === ltrim($controllerClass, '\\');
	}
}
