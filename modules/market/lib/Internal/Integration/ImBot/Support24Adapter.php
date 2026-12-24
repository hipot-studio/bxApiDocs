<?php

namespace Bitrix\Market\Internal\Integration\ImBot;

use Bitrix\Im;
use Bitrix\ImBot\Bot\Network;
use Bitrix\ImBot\Bot\Partner24;
use Bitrix\ImBot\Bot\Support24;
use Bitrix\ImBot\DialogSession;
use Bitrix\ImBot\ItrMenu;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Loader;
use Bitrix\Main\UuidGenerator;

class Support24Adapter
{
	/**
	 * @return array{targetKind:string,actualChatId:int,dialogId:string,botId:int}|null
	 */
	public function selectSupportTarget(int $userId): ?array
	{
		return $this->resolveSupportTarget($userId, false);
	}

	/**
	 * @return array{targetKind:string,actualChatId:int,dialogId:string,botId:int}|null
	 */
	public function selectOrCreateSupportTarget(int $userId): ?array
	{
		return $this->resolveSupportTarget($userId, true);
	}

	private function resolveSupportTarget(int $userId, bool $createQuestion): ?array
	{
		try
		{
			if (!$this->isAllowedUser($userId))
			{
				return null;
			}

			$botId = Support24::getBotId();
			$isAdmin = Support24::isUserAdmin($userId);
			$candidates = $isAdmin
				? Support24::getSupportQuestionList([])['multidialogs']
				: [Network::getBotAsMultidialog($botId, $userId)];
			$privateTarget = $this->buildTarget('private', $botId, 0);
			$privateSession = null;
			foreach ($candidates as $dialog)
			{
				$kind = (string)$dialog['dialogId'] === (string)$botId ? 'private' : 'question';
				$target = $this->buildTarget($kind, $botId, (int)($dialog['chatId'] ?? 0));
				if ($kind === 'private')
				{
					$privateTarget = $target;
				}
				if (!in_array(mb_strtoupper($dialog['status']), [
					Network::MULTIDIALOG_STATUS_OPEN, Network::MULTIDIALOG_STATUS_NEW,
				], true))
				{
					continue;
				}
				$session = $this->loadSession($target, $userId);
				if ($kind === 'private')
				{
					$privateSession = $session ?? [];
				}
				if ($this->isActiveSession($session) && $this->canSendToTarget($userId, $target, $session))
				{
					return $target;
				}
			}

			if ($isAdmin && Support24::allowAdditionalQuestion() && !Support24::hasBotMenu())
			{
				if (!$createQuestion)
				{
					return $this->buildTarget('question', $botId, 0);
				}

				$chatId = (int)Support24::addSupportQuestion($userId, false);

				return $chatId > 0 ? $this->buildTarget('question', $botId, $chatId) : null;
			}

			$session = $privateSession ?? $this->loadSession($privateTarget, $userId) ?? [];

			return $this->canSendToTarget($userId, $privateTarget, $session) ? $privateTarget : null;
		}
		catch (\Throwable)
		{
			return null;
		}
	}

	/** @param array{targetKind:string,actualChatId:int,dialogId:string,botId:int} $target */
	public function canSend(int $userId, array $target): bool
	{
		return $this->isAllowedUser($userId) && $this->canSendToTarget($userId, $target);
	}

	private function canSendToTarget(int $userId, array $target, ?array $session = null): bool
	{
		if (!$this->isValidTarget($target))
		{
			return false;
		}

		$question = $target['targetKind'] === 'question';
		$chatId = $target['actualChatId'];
		if ($question && !Support24::isUserAdmin($userId))
		{
			return false;
		}
		if ($question && $chatId === 0)
		{
			return Support24::allowAdditionalQuestion() && !Support24::hasBotMenu();
		}
		if ($chatId > 0)
		{
			$chat = Im\V2\Chat::getInstance($chatId)->withContextUser($userId);
			if (!$chat->checkAccess($userId)->isSuccess() || !$chat->canDo(Im\V2\Permission\Action::Send)
				|| $chat->getRelationByUserId($target['botId']) === null)
			{
				return false;
			}
			if ($question)
			{
				if ($chat->getType() !== IM_MESSAGE_CHAT || $chat->getEntityType() !== Support24::CHAT_ENTITY_TYPE
					|| $chat->getAuthorId() !== $target['botId'])
				{
					return false;
				}
			}
			elseif ($chat->getType() !== IM_MESSAGE_PRIVATE)
			{
				return false;
			}
		}
		elseif (!Im\V2\Entity\User\User::getInstance($target['botId'])->checkAccess($userId)->isSuccess())
		{
			return false;
		}

		$session ??= $this->loadSession($target, $userId);
		if ($question && !$this->isActiveSession($session))
		{
			return false;
		}
		if (Support24::hasBotMenu())
		{
			if ((int)($session['CLOSED'] ?? 1) !== 0)
			{
				return false;
			}

			$menu = new ItrMenu($target['botId']);
			if (!$menu->setDialogId($question ? $target['dialogId'] : (string)$userId)->isTrackFinished())
			{
				return false;
			}
		}

		return Network::getQuestionLimit($target['botId']) < 0
			|| (int)($session['SESSION_ID'] ?? 0) !== 0
			|| ($question ? Support24::allowAdditionalQuestion() : Network::allowAdditionalQuestion($target['botId']));
	}

	/** @param array{targetKind:string,actualChatId:int,dialogId:string,botId:int} $target */
	public function sendMessage(int $userId, array $target, string $message): string
	{
		$status = 'failed';
		try
		{
			if (!Loader::includeModule('im') || $message === ''
				|| mb_strlen($message) > Im\V2\Message::MESSAGE_MAX_LENGTH || !$this->canSend($userId, $target)
				|| ($target['targetKind'] === 'question' && $target['actualChatId'] <= 0))
			{
				return $status;
			}
			$uuid = UuidGenerator::generateV4();
			$normalized = $this->normalizeMessage($userId, $message);
			$fields = [
				'FROM_USER_ID' => $userId,
				'MESSAGE' => $message,
				'TEMPLATE_ID' => $uuid,
				'WAIT_FULL_EXECUTION' => 'Y',
				'URL_PREVIEW' => 'N',
			];
			if ($target['targetKind'] === 'private')
			{
				$fields['MESSAGE_TYPE'] = IM_MESSAGE_PRIVATE;
				$fields['TO_USER_ID'] = $target['botId'];
			}
			else
			{
				$fields['MESSAGE_TYPE'] = IM_MESSAGE_CHAT;
				$fields['TO_CHAT_ID'] = $target['actualChatId'];
			}

			$status = 'unknown';
			try
			{
				$addedId = (int)\CIMMessenger::Add($fields);
			}
			catch (\Throwable)
			{
				// A handler can fail after IM saved and linked the message.
				$addedId = 0;
			}
			$messageId = (int)(new Im\Message\Uuid($uuid))->getMessageId();
			$savedMessage = new Im\V2\Message();
			if ($messageId > 0 && ($addedId <= 0 || $addedId === $messageId)
				&& $savedMessage->load($messageId)->isSuccess()
				&& $this->matchesMessage($savedMessage, $userId, $target, $normalized))
			{
				if (\CIMMessageParam::Get($messageId, Network::MESSAGE_PARAM_DELIVERED) === 'N')
				{
					return 'failed';
				}

				if ($addedId > 0)
				{
					return 'completed';
				}
			}
		}
		catch (\Throwable)
		{
			// An uncertain send must not be reported as completed.
		}

		return $status;
	}

	public function isCurrentUser(int $userId): bool
	{
		return $userId > 0 && (int)CurrentUser::get()->getId() === $userId;
	}

	public function normalizeMessage(int $userId, string $message): string
	{
		Loader::requireModule('im');
		$prepared = (new Im\V2\Message())->setContextUser($userId)->setMessage($message);
		$prepared->filterMessageText();

		return $prepared->getMessage();
	}

	private function isAllowedUser(int $userId): bool
	{
		if ($userId <= 0 || !$this->isCurrentUser($userId)
			|| !Loader::includeModule('bitrix24') || !Loader::includeModule('im')
			|| !Loader::includeModule('imbot') || !Support24::isEnabled())
		{
			return false;
		}
		$bot = Im\V2\Entity\User\Data\BotData::getInstance(Support24::getBotId());
		if (!$bot->exists() || !str_starts_with($bot->getCode(), Network::BOT_CODE))
		{
			return false;
		}
		if (Support24::isActivePartnerSupport())
		{
			return Support24::isUserIntegrator($userId) && Partner24::allowIntegratorAccessAlongSupport24();
		}
		if (Support24::getSupportLevel() === Support24::SUPPORT_LEVEL_PAID)
		{
			return Support24::isActivePaidSupportForUser($userId);
		}
		if (Support24::isUserIntegrator($userId))
		{
			return true;
		}
		if (Support24::getFreeSupportLifeTime() !== Support24::SUPPORT_TIME_UNLIMITED
			&& (int)Option::get('imbot', Support24::OPTION_BOT_FREE_START_DATE, 0) <= 0)
		{
			return false;
		}

		return Support24::isActiveSupportForUser($userId)
			&& Support24::isActiveFreeSupport() && Support24::isActiveFreeSupportForUser($userId);
	}

	private function buildTarget(string $kind, int $botId, int $chatId): array
	{
		return ['targetKind' => $kind, 'actualChatId' => $chatId,
			'dialogId' => $kind === 'private' ? (string)$botId : 'chat' . $chatId, 'botId' => $botId];
	}

	private function isValidTarget(array $target): bool
	{
		return isset($target['targetKind'], $target['actualChatId'],
			$target['dialogId'], $target['botId']) && is_int($target['actualChatId'])
			&& $target['actualChatId'] >= 0 && $target
				=== $this->buildTarget($target['targetKind'], Support24::getBotId(), $target['actualChatId'])
			&& in_array($target['targetKind'], ['private', 'question'], true);
	}

	private function loadSession(array $target, int $userId): ?array
	{
		return (new DialogSession($target['botId'],
			$target['targetKind'] === 'private' ? (string)$userId : $target['dialogId']))->load();
	}

	private function isActiveSession(?array $session): bool
	{
		return $session !== null && (int)($session['CLOSED'] ?? 1) === 0
			&& in_array($session['STATUS'], [Network::MULTIDIALOG_STATUS_OPEN, Network::MULTIDIALOG_STATUS_NEW], true);
	}

	private function matchesMessage(Im\V2\Message $savedMessage, int $userId, array $target, string $message): bool
	{
		if ($savedMessage->getAuthorId() !== $userId
			|| $savedMessage->getMessage() !== $message)
		{
			return false;
		}
		if ($target['actualChatId'] > 0)
		{
			return $savedMessage->getChatId() === $target['actualChatId'];
		}
		$chat = $savedMessage->getChat();

		return $chat->getType() === IM_MESSAGE_PRIVATE && $chat->getRelations()->hasUser($userId, $chat->getChatId())
			&& $chat->getRelations()->hasUser($target['botId'], $chat->getChatId());
	}
}
