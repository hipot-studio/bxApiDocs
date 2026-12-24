<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Helper;

use Bitrix\Im\V2\Entity\User\User;
use Bitrix\Main\Application;
use Bitrix\Main\Loader;
use Bitrix\Main\ModuleManager;

class GuestUserHelper
{
	/** @var array<int, bool> request-scoped verdicts: MCP builds ask once per authorization */
	private static array $guestVerdicts = [];

	/**
	 * Tells whether the user is a chat guest (EXTERNAL_AUTH_ID = im_guest).
	 *
	 * Null means the type is undetermined: a non-positive identifier, an unknown user or a failed read.
	 * Callers decide what an undetermined type means for them, see isMcpAllowed() below.
	 *
	 * @param int $userId User identifier.
	 * @return bool|null True for a chat guest, false for anyone else, null if undetermined.
	 */
	public static function isChatGuest(int $userId): ?bool
	{
		if ($userId <= 0)
		{
			return null;
		}

		if (isset(self::$guestVerdicts[$userId]))
		{
			return self::$guestVerdicts[$userId];
		}

		$isGuest = self::readGuestFlag($userId);
		if ($isGuest !== null)
		{
			// an undetermined type may be a transient failure, so only a determined verdict is kept
			self::$guestVerdicts[$userId] = $isGuest;
		}

		return $isGuest;
	}

	private static function readGuestFlag(int $userId): ?bool
	{
		try
		{
			if (!ModuleManager::isModuleInstalled('im'))
			{
				// chat guests exist only with the im module, so there is nothing left to determine
				return false;
			}

			if (!Loader::includeModule('im'))
			{
				// im is installed but did not load: the type stays undetermined instead of reading
				// as "not a guest", otherwise a live guest signature would pass the MCP check
				return null;
			}

			$user = User::getInstance($userId);

			// An unknown identifier gives a NullUser whose type is a regular user, so existence is
			// checked explicitly: an unknown user stays undetermined instead of passing as "not a guest".
			return $user->isExist() ? $user->isGuest() : null;
		}
		catch (\Throwable $exception)
		{
			// an undetermined type denies both assistant access and MCP, so the cause must stay traceable
			Application::getInstance()->getExceptionHandler()->writeToLog($exception);

			return null;
		}
	}

	/**
	 * Tells whether MCP servers and tools may be issued for the user.
	 *
	 * MCP is signed for a portal user, so a chat guest never gets it. Fail-closed:
	 * an undetermined user type denies MCP as well.
	 *
	 * @param int $userId User identifier.
	 * @return bool
	 */
	public static function isMcpAllowed(int $userId): bool
	{
		return self::isChatGuest($userId) === false;
	}
}
