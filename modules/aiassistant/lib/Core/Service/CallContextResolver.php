<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Service;

use Bitrix\AiAssistant\Core\Dto\MessageDto;
use Bitrix\AiAssistant\Core\Dto\SessionOriginDto;
use Bitrix\AiAssistant\Core\Enum\ChatSurface;
use Bitrix\AiAssistant\Core\Enum\ChatType;
use Bitrix\AiAssistant\Core\Enum\UserPlatform;
use Bitrix\AiAssistant\Core\Helper\ChatScenarioHelper;
use Bitrix\Im\V2\Chat;
use Bitrix\Main\Application;
use Bitrix\Main\Web\UserAgent\Platform;

/**
 * Tells where a chat request came from: the kind of chat and the surface of entry.
 *
 * Both values are tracing dimensions only, so a value that could not be measured is null and the
 * caller omits the key: a request body must never claim a fact nobody measured. Nothing here
 * throws — observability may not break a turn of the chat.
 */
class CallContextResolver
{
	private const MESSENGER_MODULE_ID = 'im';

	public function resolveChatType(MessageDto $messageDto): ?ChatType
	{
		if ($messageDto->chatId <= 0)
		{
			return null;
		}

		try
		{
			$chat = $this->resolveChat($messageDto->chatId);

			if (!$chat->isExist())
			{
				return null;
			}

			$senderBotId = (int)($messageDto->params['senderBotId'] ?? 0);

			return $this->isOneToOneWithBot($chat, $senderBotId) ? ChatType::Bot : ChatType::Group;
		}
		catch (\Throwable)
		{
			return null;
		}
	}

	/**
	 * The surface is a property of the request the user made, so only a turn born of such a request
	 * has one at all. A turn started by anything else — a scheduled run, and every future origin
	 * beside it — is carried by a request of its own: a queue worker rides a web hit of a stranger,
	 * whose device says nothing about this user or this turn. Such a turn stays unmeasured, which is
	 * why the origin of the turn decides here and not the surrounding request.
	 */
	public function resolveChatSurface(MessageDto $messageDto, ?SessionOriginDto $origin): ?ChatSurface
	{
		if ($origin?->type !== SessionOriginDto::TYPE_CHAT)
		{
			return null;
		}

		try
		{
			return $this->measureChatSurface($messageDto);
		}
		catch (\Throwable)
		{
			return null;
		}
	}

	/**
	 * The order of the checks is fixed: the mobile app carries the marker of a mobile device as
	 * well, so its own marker has to be read first.
	 */
	private function measureChatSurface(MessageDto $messageDto): ?ChatSurface
	{
		if (($messageDto->params['userPlatform'] ?? null) === UserPlatform::Mobile->value)
		{
			return ChatSurface::MobileApp;
		}

		$userAgent = $this->getUserAgent();
		if ($userAgent === '')
		{
			// A background agent runs without a request of its own, and the surface stays unknown.
			return null;
		}

		if ($this->isMobileBrowser($userAgent))
		{
			return ChatSurface::MobileWeb;
		}

		return $this->resolveWebSurface($messageDto);
	}

	/**
	 * The canonical classifier decides first; the second rule only covers what it cannot see.
	 * A browser of iPadOS sends a desktop-class user agent that names Macintosh, and the classifier
	 * checks macOS before iOS, so an iPad reads there as a Mac. A Mac of its own never carries the
	 * Mobile token of a mobile browser, and the native application is recognised earlier anyway —
	 * by params['userPlatform'] above and by the bitrixmobile / bitrix24 branch of the classifier —
	 * so the pair cannot claim a desktop.
	 *
	 * What stays out of reach: iPadOS asked for the desktop version of a site drops the token too and
	 * sends a string no server can tell from a Mac. Such a request stays a web surface.
	 */
	private function isMobileBrowser(string $userAgent): bool
	{
		if (Platform::fromUserAgent($userAgent)->isMobile())
		{
			return true;
		}

		$userAgent = strtolower($userAgent);

		return str_contains($userAgent, 'macintosh') && str_contains($userAgent, 'mobile');
	}

	/**
	 * A one-to-one dialog with the bot is either the dedicated copilot chat of a single user or
	 * the private chat the personal Marta chat lives in.
	 *
	 * IM_TYPE_PRIVATE names the dialog of two people as well, and a bot mentioned in such a dialog
	 * answers from outside it, so the private branch holds only while the bot is a member of the
	 * chat. Membership is read from the relation cache of the chat, warmed earlier in the turn.
	 * A turn that names no bot is no dialog with one either, and counts as a group.
	 */
	private function isOneToOneWithBot(Chat $chat, int $senderBotId): bool
	{
		if (ChatScenarioHelper::isOneToOneCopilot($chat))
		{
			return true;
		}

		return $chat->getType() === Chat::IM_TYPE_PRIVATE
			&& $senderBotId > 0
			&& $chat->getRelationByUserId($senderBotId) !== null;
	}

	/**
	 * Repeats the web rule of the messenger analytics (private CopilotModesSnapshot::resolveChatType()
	 * of module im): the messenger page counts as general only for the very chat opened in its
	 * layout, since the widget is available over the messenger as well.
	 */
	private function resolveWebSurface(MessageDto $messageDto): ChatSurface
	{
		$pageContext = $messageDto->params['pageContext'] ?? null;
		if (!is_array($pageContext))
		{
			return ChatSurface::General;
		}

		$module = $pageContext['system']['module'] ?? null;
		if (!is_string($module))
		{
			return ChatSurface::General;
		}

		$module = trim($module);
		if ($module === '')
		{
			return ChatSurface::General;
		}

		if ($module !== self::MESSENGER_MODULE_ID)
		{
			return ChatSurface::Sidebar;
		}

		$currentChatId = filter_var(
			$pageContext['custom']['im']['currentChat']['chatId']
				?? $pageContext['custom']['im']['currentchat']['chatid']
				?? null,
			FILTER_VALIDATE_INT,
		);
		if ($currentChatId === false)
		{
			return ChatSurface::Sidebar;
		}

		return $currentChatId === $messageDto->chatId ? ChatSurface::General : ChatSurface::Sidebar;
	}

	/** @internal protected only as a test seam (tests hand over a chat); not a stable override point. */
	protected function resolveChat(int $chatId): Chat
	{
		return Chat::getInstance($chatId);
	}

	/** @internal protected only as a test seam (tests hand over a user agent); not a stable override point. */
	protected function getUserAgent(): string
	{
		return (string)Application::getInstance()->getContext()->getRequest()->getUserAgent();
	}
}
