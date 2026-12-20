<?php

namespace Bitrix\Call\Rest;

use Bitrix\Call\CallChatMessage;
use Bitrix\Call\NotifyService;
use Bitrix\Im\Chat;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Rest\RestException;

if (!Loader::includeModule('rest'))
{
	return;
}

/**
 * @internal
 */
class Handler extends \IRestService
{
	public static function onRestServiceBuildDescription(): array
	{
		return [
			'call' => [
				'call.user.register' => ['callback' => [__CLASS__, 'registerCallUser'], 'options' => ['private' => true]],
				'call.user.update' => ['callback' => [__CLASS__, 'updateCallUser'], 'options' => ['private' => true]],
				'call.user.force.rename' => ['callback' => [__CLASS__, 'forceRenameCallUser'], 'options' => ['private' => true]],
				'call.channel.public.list' => ['callback' => [__CLASS__, 'getCallChannelPublicList'], 'options' => ['private' => true]],

				'call.videoconf.share.change' => ['callback' => [__CLASS__, 'changeVideoconfShare'], 'options' => ['private' => true]],
				'call.videoconf.password.check' => ['callback' => [__CLASS__, 'checkVideoconfPassword'], 'options' => ['private' => true]],
			]
		];
	}

	/**
	 * @restMethod call.user.register
	 * @return array
	 */
	public static function registerCallUser($params, $n, \CRestServer $server)
	{
		global $APPLICATION;

		if ($server->getAuthType() !== Auth::AUTH_TYPE)
		{
			throw new RestException("Access for this method allowed only by call authorization.", "WRONG_AUTH_TYPE", \CRestServer::STATUS_FORBIDDEN);
		}

		$params = array_change_key_case($params, \CASE_UPPER);

		Loader::includeModule('im');

		$aliasData = \Bitrix\Im\Alias::get($params['ALIAS']);
		if (!$aliasData)
		{
			// Uniform guest pre-registration rejection body (variant c): a wrong alias must not be
			// distinguishable from a missing / inactive / password-protected conference by response body.
			throw new RestException(
				Auth::ACCESS_DENIED_ERROR_DESCRIPTION,
				Auth::ACCESS_DENIED_ERROR_CODE,
				\CRestServer::STATUS_FORBIDDEN
			);
		}

		// Resolve videoconf_id from the auth-gated request. Auth::onRestCheckAuth checks the password
		// against the OUTER server's videoconf_id; inside a REST batch $server is the batch item whose
		// getQuery() carries the inner command's params, so read the top-level CRestServer instance to
		// stay bound to the conference whose password was actually verified (Mantis 251236).
		$videoconfId = (int)(\CRestServer::instance()->getQuery()['videoconf_id'] ?? 0);
		self::assertConferenceMatchesAlias($videoconfId, $aliasData);

		//1. check session info $_SESSION['LIVECHAT']['REGISTER'] - already registered?
		if (
			isset($_SESSION['CALL']['REGISTER'])
			&& $_SESSION['CALL']['REGISTER']
			&&
			!(
				isset($params['USER_HASH'])
				&& trim($params['USER_HASH'])
				&& preg_match("/^[a-fA-F0-9]{32}$/i", $params['USER_HASH'])
			)
		)
		{
			$params['USER_HASH'] = $_SESSION['CALL']['REGISTER']['hash'];
		}

		//2. register user
		$userData = User::register([
			'NAME' => $params['NAME'] ?? '',
			'LAST_NAME' => $params['LAST_NAME'] ?? '',
			'AVATAR' => $params['AVATAR'] ?? '',
			'EMAIL' => $params['EMAIL'] ?? '',
			'PERSONAL_WWW' => $params['WWW'] ?? '',
			'PERSONAL_GENDER' => $params['GENDER'] ?? '',
			'WORK_POSITION' => $params['POSITION'] ?? '',
			'USER_HASH' => $params['USER_HASH'] ?? '',
		]);
		if (!$userData)
		{
			throw new RestException(
				User::getError()->msg,
				User::getError()->code,
				\CRestServer::STATUS_WRONG_REQUEST
			);
		}

		//3. authorize
		Auth::authorizeById($userData['ID'], true, true);

		$userCount = (int)\CIMChat::GetUserCount($aliasData['ENTITY_ID']);
		$newUserMessageThreshold = (int)Option::get('call', 'call_suppress_new_user_message_count', 50);
		$suppressNewUserMessage = $userCount > $newUserMessageThreshold;

		//4. add to dialog
		$chat = new \CIMChat(0);
		$chat->AddUser(
			chatId: $aliasData['ENTITY_ID'],
			userId: $userData['ID'],
			hideHistory: null,
			skipMessage: $suppressNewUserMessage,
			skipRecent: true
		);
		if ($exception = $APPLICATION->GetException())
		{
			if ($exception->GetID() !== 'NOTHING_TO_ADD')
			{
				throw new RestException(
					"You don't have access",
					"WRONG_REQUEST",
					\CRestServer::STATUS_WRONG_REQUEST
				);
			}
		}

		if ($suppressNewUserMessage && $userCount === $newUserMessageThreshold + 1)
		{
			self::sendNewUserLimitMessage((int)$aliasData['ENTITY_ID'], (int)$userData['ID'], $newUserMessageThreshold);
		}

		//5. return id and hash
		$result = [
			'id' => (int)$userData['ID'],
			'hash' => $userData['HASH'],
			'created' => $userData['CREATED'],
			'hasCustomName' => (bool)($userData['HAS_CUSTOM_NAME'] ?? false),
			'userToken' => \Bitrix\Call\JwtCall::getUserJwt((int)$userData['ID']),
		];

		$_SESSION['CALL']['REGISTER'] = $result;

		//6. send notification to chat owner
		$chatData = \CIMChat::GetChatData(['ID' => $aliasData['ENTITY_ID']]);
		$chatTitle = $chatData['chat'][$aliasData['ENTITY_ID']]['name'];
		$chatOwnerId = $chatData['chat'][$aliasData['ENTITY_ID']]['owner'];

		$publicLink = $aliasData['LINK'];

		$message = fn (?string $languageId = null) => Loc::getMessage(
				"IM_VIDEOCONF_NEW_GUEST",
				['#CHAT_TITLE#' => $chatTitle],
				$languageId
			) . "[br]" . "<a href='{$publicLink}'>" . Loc::getMessage("IM_VIDEOCONF_JOIN_LINK", null, $languageId) . "</a>";
		$title = fn (?string $languageId = null) => Loc::getMessage('IM_VIDEOCONF_NEW_GUEST_TITLE', null, $languageId);

		\CIMNotify::Add([
			'TO_USER_ID' => $chatOwnerId,
			'NOTIFY_MODULE' => 'im',
			'NOTIFY_EVENT' => 'videconf_new_guest',
			'NOTIFY_TITLE' => $title,
			'NOTIFY_MESSAGE' => $message,
			"PARAMS" => [
				'COMPONENT_PARAMS' => [
					'SUBJECT' => $title,
					'SYSTEM_ICON' => 'videoConf'
				],
			],
		]);

		return $result;
	}

	/**
	 * Ensures a conference guest can only be added to the chat of the conference whose password
	 * was checked. The conference resolved by videoconf_id and the chat resolved by alias must be
	 * the same, otherwise an open conference could be used to slip into a foreign protected chat.
	 * Conference activity is not checked here - that stays the responsibility of Auth::onRestCheckAuth.
	 */
	private static function assertConferenceMatchesAlias(int $videoconfId, array $aliasData): void
	{
		// The match only needs the conference's chat id: select it straight off the joined alias
		// instead of hydrating the full Conference model (chat, author, relations, decrypted password).
		$conferenceData = \Bitrix\Call\Model\ConferenceTable::query()
			->setSelect(['CHAT_ID' => 'ALIAS.ENTITY_ID'])
			->where('ID', $videoconfId)
			->where('ALIAS.ENTITY_TYPE', \Bitrix\Call\Conference::ALIAS_TYPE)
			->setLimit(1)
			->fetch()
		;

		if (
			$conferenceData === false
			|| (int)$aliasData['ENTITY_ID'] !== (int)$conferenceData['CHAT_ID']
		)
		{
			throw new RestException(
				Auth::ACCESS_DENIED_ERROR_DESCRIPTION,
				Auth::ACCESS_DENIED_ERROR_CODE,
				\CRestServer::STATUS_FORBIDDEN
			);
		}
	}

	/**
	 * @restMethod call.user.update
	 */
	public static function updateCallUser($params, $n, \CRestServer $server): array
	{
		if ($server->getAuthType() !== Auth::AUTH_TYPE)
		{
			throw new RestException(
				"Access for this method allowed only by call authorization.",
				"WRONG_AUTH_TYPE",
				\CRestServer::STATUS_FORBIDDEN
			);
		}

		$params = array_change_key_case($params, \CASE_UPPER);
		$params['NAME'] = self::normalizeGuestName($params['NAME'] ?? null);
		if ($params['NAME'] === '')
		{
			throw new RestException("User NAME can't be empty", "USER_NAME_EMPTY", \CRestServer::STATUS_WRONG_REQUEST);
		}

		/** @var \CUser $USER */
		global $USER;
		$currentUserId = (int)$USER->GetID();

		Loader::includeModule('im');
		$relations = self::resolveChatRelationsForNotification((int)($params['CHAT_ID'] ?? 0), $currentUserId);

		$isNameChanged = (string)$USER->GetParam("NAME") !== $params['NAME'];
		if ($isNameChanged)
		{
			$userManager = new \CUser;
			$userManager->Update($currentUserId, [
				'NAME' => $params['NAME']
			]);

			if (Loader::includeModule('pull'))
			{
				\Bitrix\Pull\Event::add(array_keys($relations), [
					'module_id' => 'im',
					'command' => 'callUserNameUpdate',
					'params' => [
						'userId' => $currentUserId,
						'name' => $params['NAME']
					],
					'extra' => \Bitrix\Im\Common::getPullExtra()
				]);
			}
		}

		return [
			'id' => $USER->GetID(),
			'hash' => mb_substr($USER->GetParam('XML_ID'), mb_strlen(Auth::AUTH_TYPE) + 1),
			// Reissue only after a rename: updateUserJwt drops the static name caches of
			// \Bitrix\Im\User and \CIMContactList, which an unchanged name does not need.
			'userToken' => $isNameChanged
				? \Bitrix\Call\JwtCall::updateUserJwt($USER->GetID())
				: \Bitrix\Call\JwtCall::getUserJwt($USER->GetID()),
		];
	}

	/**
	 * Strips edge whitespace from a guest name the way the conference client does: PHP trim() keeps
	 * the no-break space, so a name of U+00A0 alone would pass as non-empty and render blank.
	 * A single pass over the edges keeps the cost linear for any input; a trailing-whitespace regex
	 * goes quadratic on long inner runs when PCRE JIT is off. 0xC2 is never a UTF-8 continuation byte,
	 * so the 0xC2 0xA0 pair cannot cut a neighbouring character.
	 */
	private static function normalizeGuestName($name): string
	{
		if (!is_string($name))
		{
			return '';
		}

		$asciiSpaces = " \t\n\r\x0B\f";
		$start = 0;
		$end = strlen($name);

		while ($start < $end)
		{
			if (str_contains($asciiSpaces, $name[$start]))
			{
				$start++;
			}
			elseif ($name[$start] === "\xC2" && $start + 1 < $end && $name[$start + 1] === "\xA0")
			{
				$start += 2;
			}
			else
			{
				break;
			}
		}

		while ($end > $start)
		{
			if (str_contains($asciiSpaces, $name[$end - 1]))
			{
				$end--;
			}
			elseif ($name[$end - 1] === "\xA0" && $end - 2 >= $start && $name[$end - 2] === "\xC2")
			{
				$end -= 2;
			}
			else
			{
				break;
			}
		}

		return substr($name, $start, $end - $start);
	}

	/**
	 * Resolves the chat relations a guest rename notification may be broadcast to. CHAT_ID comes from
	 * user input, so membership is verified before any side effect: the relations are both the
	 * permission check and the recipient list. A foreign chat and a missing one share a single error
	 * code, so the response cannot be used to probe which chats exist.
	 *
	 * @return array<int, array> relations keyed by user id
	 */
	private static function resolveChatRelationsForNotification(int $chatId, int $userId): array
	{
		if ($chatId <= 0)
		{
			throw new RestException("Chat ID can't be empty", "CHAT_ID_EMPTY", \CRestServer::STATUS_WRONG_REQUEST);
		}

		$relations = \Bitrix\Im\Chat::getRelation($chatId, ['WITHOUT_COUNTERS' => 'Y']);
		if (!isset($relations[$userId]))
		{
			throw new RestException(
				"You don't have access to this chat",
				"NO_ACCESS",
				\CRestServer::STATUS_WRONG_REQUEST
			);
		}

		return $relations;
	}

	/**
	 * @restMethod call.user.force.rename
	 */
	public static function forceRenameCallUser($params, $n, \CRestServer $server): void
	{
		global $USER;

		$params = array_change_key_case($params, CASE_UPPER);
		$params['CHAT_ID'] = (int)$params['CHAT_ID'];
		$params['USER_ID'] = (int)$params['USER_ID'];
		$params['NAME'] = self::normalizeGuestName($params['NAME'] ?? null);

		if ($params['NAME'] === '')
		{
			throw new RestException("User NAME can't be empty", "USER_NAME_EMPTY", \CRestServer::STATUS_WRONG_REQUEST);
		}
		if ($params['CHAT_ID'] <= 0)
		{
			throw new RestException("Chat ID can't be empty", "CHAT_ID_EMPTY", \CRestServer::STATUS_WRONG_REQUEST);
		}
		if ($params['USER_ID'] <= 0)
		{
			throw new RestException("User ID can't be empty", "USER_ID_EMPTY", \CRestServer::STATUS_WRONG_REQUEST);
		}

		Loader::includeModule('im');

		//check if current user if owner of chat
		$chat = \Bitrix\Im\Model\ChatTable::getRowById($params['CHAT_ID']);
		if (!$chat)
		{
			throw new RestException("Chat was not found", "CHAT_NOT_FOUND", \CRestServer::STATUS_WRONG_REQUEST);
		}
		$owner = (int)$chat['AUTHOR_ID'];
		if ((int)$USER->GetID() !== $owner)
		{
			throw new RestException("You cannot perform this operation", "NO_ACCESS", \CRestServer::STATUS_WRONG_REQUEST);
		}

		//check if renamed user is call auth
		$userToRename = \Bitrix\Im\User::getInstance($params['USER_ID']);
		if (!$userToRename)
		{
			throw new RestException("User was not found", "USER_NOT_FOUND", \CRestServer::STATUS_WRONG_REQUEST);
		}
		$externalAuth = $userToRename->getExternalAuthId();
		if ($externalAuth !== Auth::AUTH_TYPE)
		{
			throw new RestException("You cannot rename this user", "WRONG_USER_AUTH_TYPE", \CRestServer::STATUS_WRONG_REQUEST);
		}

		$relations = \Bitrix\Im\Chat::getRelation($params['CHAT_ID'], ['WITHOUT_COUNTERS' => 'Y']);
		if (!isset($relations[$params['USER_ID']]))
		{
			throw new RestException("User is not a member of this chat", "USER_NOT_IN_CHAT", \CRestServer::STATUS_WRONG_REQUEST);
		}

		$userManager = new \CUser;
		$userManager->Update($params['USER_ID'], [
			'NAME' => $params['NAME']
		]);

		if (Loader::includeModule('pull'))
		{
			\Bitrix\Pull\Event::add(array_keys($relations), [
				'module_id' => 'im',
				'command' => 'callUserNameUpdate',
				'params' => [
					'userId' => $params['USER_ID'],
					'name' => $params['NAME']
				],
				'extra' => \Bitrix\Im\Common::getPullExtra()
			]);
		}
	}

	/**
	 * @restMethod call.channel.public.list
	 */
	public static function getCallChannelPublicList($params, $n, \CRestServer $server)
	{
		$params = array_change_key_case($params, \CASE_UPPER);

		Loader::includeModule('pull');

		$type = \CPullChannel::TYPE_PRIVATE;
		if ($params['APPLICATION'] == 'Y')
		{
			$clientId = $server->getClientId();
			if (!$clientId)
			{
				throw new RestException("Get application public channel available only for application authorization.", "WRONG_AUTH_TYPE", \CRestServer::STATUS_WRONG_REQUEST);
			}
			$type = $clientId;
		}

		$users = [];
		if (is_string($params['USERS']))
		{
			$params['USERS'] = \CUtil::JsObjectToPhp($params['USERS']);
		}
		if (is_array($params['USERS']))
		{
			foreach ($params['USERS'] as $userId)
			{
				$userId = intval($userId);
				if ($userId > 0)
				{
					$users[$userId] = $userId;
				}
			}
		}

		if (empty($users))
		{
			throw new RestException("A wrong format for the USERS field is passed", "INVALID_FORMAT", \CRestServer::STATUS_WRONG_REQUEST);
		}

		$chatId = (int)$params['CALL_CHAT_ID'];

		if (!$chatId)
		{
			throw new RestException("No chat id", "INVALID_FORMAT", \CRestServer::STATUS_WRONG_REQUEST);
		}

		/** @var \CUser $USER */
		global $USER;
		$users = self::filterChatMembers($chatId, $users, (int)$USER->GetID());
		if (empty($users))
		{
			return [];
		}

		$configParams = [];
		$configParams['TYPE'] = $type;
		$configParams['USERS'] = $users;
		$configParams['JSON'] = true;

		$config = \Bitrix\Pull\Channel::getPublicIds($configParams);
		if ($config === false)
		{
			throw new RestException("Push & Pull server is not configured", "SERVER_ERROR", \CRestServer::STATUS_INTERNAL);
		}

		return $config;
	}

	/**
	 * Narrows the requested users down to members of the chat. The caller must be a member too:
	 * a foreign chat and a missing one share a single error code, so the response cannot be used
	 * to probe which chats exist.
	 *
	 * @param int[] $userIds
	 * @return array<int, int> member ids keyed by themselves
	 */
	private static function filterChatMembers(int $chatId, array $userIds, int $currentUserId): array
	{
		if ($currentUserId <= 0)
		{
			throw self::createNoChatAccessException();
		}

		Loader::includeModule('im');

		$members = [];
		$rows = \Bitrix\Im\Model\RelationTable::getList([
			'select' => ['USER_ID'],
			'filter' => [
				'=CHAT_ID' => $chatId,
				'@USER_ID' => array_values(array_unique([...$userIds, $currentUserId])),
			],
		]);
		while ($row = $rows->fetch())
		{
			$memberId = (int)$row['USER_ID'];
			$members[$memberId] = $memberId;
		}

		if (!isset($members[$currentUserId]))
		{
			throw self::createNoChatAccessException();
		}

		return array_intersect_key($members, array_flip($userIds));
	}

	private static function createNoChatAccessException(): RestException
	{
		return new RestException(
			"You don't have access to this chat",
			"NO_ACCESS",
			\CRestServer::STATUS_WRONG_REQUEST
		);
	}

	/**
	 * @restMethod call.videoconf.share.change
	 */
	public static function changeVideoconfShare($params, $n, \CRestServer $server)
	{
		global $USER;
		$userName = $USER->GetFullName();
		$params = array_change_key_case($params, \CASE_UPPER);

		Loader::includeModule('im');

		if (!\Bitrix\Im\Common::isDialogId($params['DIALOG_ID']))
		{
			throw new RestException("Dialog ID can't be empty", "DIALOG_ID_EMPTY", \CRestServer::STATUS_WRONG_REQUEST);
		}

		//check owner
		$chatId = \Bitrix\Im\Dialog::getChatId($params['DIALOG_ID']);
		$chatData = \Bitrix\Im\Chat::getById($chatId);

		if ($USER->GetID() != $chatData['OWNER'])
		{
			throw new RestException("You don't have access to this chat", "ACCESS_ERROR", \CRestServer::STATUS_WRONG_REQUEST);
		}

		//get chat users and delete guests
		$chatUsers = \Bitrix\Im\Chat::getUsers($chatId);
		$externalTypes = \Bitrix\Main\UserTable::getExternalUserTypes();

		$chat = new \CIMChat($USER->GetId());
		foreach ($chatUsers as $user)
		{
			if (in_array($user['external_auth_id'], $externalTypes, true))
			{
				$chat->DeleteUser($chatId, $user['id']);
			}
		}

		//get alias
		$aliasData = \Bitrix\Im\Alias::getByEntity('VIDEOCONF', $chatId);

		//generate new alias and update
		$newCode = \Bitrix\Im\Alias::generateUnique();
		$updateResult = \Bitrix\Im\Alias::update($aliasData['ID'], [
			'ALIAS' => $newCode,
			'ENTITY_TYPE' => 'VIDEOCONF',
			'ENTITY_ID' => $chatId
		]);

		if (!$updateResult)
		{
			throw new RestException("Can't update alias", "ACCESS_ERROR", \CRestServer::STATUS_WRONG_REQUEST);
		}

		$newLink = \Bitrix\Im\Alias::get($newCode)['LINK'];

		//add message to chat
		$attach = new \CIMMessageParamAttach(null);
		$attach->AddLink(
			[
				"NAME" => $newLink,
				"DESC" => GetMessage("IM_VIDEOCONF_SHARE_UPDATED_LINK", ['#USER_NAME#' => htmlspecialcharsback($userName)]),
				"LINK" => $newLink
			]
		);

		\CIMChat::AddMessage(
			[
				"TO_CHAT_ID" => $chatId,
				"SYSTEM" => 'Y',
				"FROM_USER_ID" => $USER->GetID(),
				"MESSAGE" => GetMessage("IM_VIDEOCONF_LINK_TITLE"),
				"ATTACH" => $attach
			]
		);

		//send pull with changed alias

		$relations = \Bitrix\Im\Chat::getRelation($chatId, ['WITHOUT_COUNTERS' => 'Y']);
		if (Loader::includeModule('pull'))
		{
			\Bitrix\Pull\Event::add(array_keys($relations), [
				'module_id' => 'im',
				'command' => 'videoconfShareUpdate',
				'params' => [
					'newCode' => $newCode,
					'newLink' => $newLink,
					'dialogId' => $params['DIALOG_ID']
				],
				'extra' => \Bitrix\Im\Common::getPullExtra()
			]);
		}

		return true;
	}

	/**
	 * @restMethod call.videoconf.password.check
	 */
	public static function checkVideoconfPassword($params, $n, \CRestServer $server)
	{
		$params = array_change_key_case($params, \CASE_UPPER);

		if (!$params['PASSWORD'])
		{
			throw new RestException("Password can't be empty", "PASSWORD_EMPTY", \CRestServer::STATUS_WRONG_REQUEST);
		}
		if (!$params['ALIAS'])
		{
			throw new RestException("Alias can't be empty", "ALIAS_EMPTY", \CRestServer::STATUS_WRONG_REQUEST);
		}

		$conference = \Bitrix\Call\Conference::getByAlias($params['ALIAS']);
		if ($conference && $conference->getPassword() === $params['PASSWORD'])
		{
			//create cache for current confId and sessId
			$storage = \Bitrix\Main\Application::getInstance()->getLocalSession('conference_check_' . $conference->getId());
			$storage->set('checked', true);

			Loader::includeModule('im');

			//add user to chat
			$currentUserId = \Bitrix\Main\Engine\CurrentUser::get()->getId();
			$isUserInChat = Chat::isUserInChat($conference->getChatId());
			if ($currentUserId && !$isUserInChat)
			{
				$userCount = (int)\CIMChat::GetUserCount($conference->getChatId());
				$newUserMessageThreshold = (int)Option::get('call', 'call_suppress_new_user_message_count', 50);
				$suppressNewUserMessage = $userCount > $newUserMessageThreshold;

				$chat = new \CIMChat(0);
				$addingResult = $chat->AddUser(
					chatId: $conference->getChatId(),
					userId: $currentUserId,
					hideHistory: null,
					skipMessage: $suppressNewUserMessage,
					skipRecent: true
				);
				if (!$addingResult)
				{
					throw new RestException("Error during adding user to chat", "ADDING_TO_CHAT_ERROR", \CRestServer::STATUS_WRONG_REQUEST);
				}

				if ($suppressNewUserMessage && $userCount === $newUserMessageThreshold + 1)
				{
					self::sendNewUserLimitMessage($conference->getChatId(), (int)$currentUserId, $newUserMessageThreshold);
				}
			}

			return true;
		}

		return false;
	}

	private static function sendNewUserLimitMessage(int $chatId, int $userId, int $newUserThreshold = 50): void
	{
		$chat = \Bitrix\Im\V2\Chat::getInstance($chatId);
		if (!$chat || $chat instanceof \Bitrix\Im\V2\Chat\NullChat)
		{
			return;
		}

		if (NotifyService::getInstance()->findMessage($chatId, 0, NotifyService::MESSAGE_TYPE_NEW_USER_LIMIT) !== null)
		{
			return;
		}

		$message = CallChatMessage::makeNewUserLimitReachedMessage($newUserThreshold);

		$sendingConfig = (new \Bitrix\Im\V2\Message\Send\SendingConfig())
			->enableSkipCounterIncrements()
			->enableSkipUrlIndex()
		;
		$context = (new \Bitrix\Im\V2\Service\Context())->setUser($userId);

		NotifyService::getInstance()->sendMessageDeferred($chat, $message, $sendingConfig, $context);
	}
}
