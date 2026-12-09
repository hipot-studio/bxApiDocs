<?php
namespace Bitrix\Landing\Chat;

use \Bitrix\Landing\Manager;
use \Bitrix\Landing\File;
use \Bitrix\Landing\Rights;
use \Bitrix\Landing\Site\Type;
use \Bitrix\Landing\Internals\BlockTable;

use \Bitrix\Main\Localization\Loc;

Loc::loadMessages(__FILE__);

class Chat extends \Bitrix\Landing\Internals\BaseTable
{
	/**
	 * Internal class.
	 * @var string
	 */
	public static $internalClass = 'ChatTable';

	/**
	 * Check file id and returns id.
	 * @param int $avatarId Avatar (file) id.
	 * @return int
	 */
	protected static function getAvatarId($avatarId)
	{
		$avatar = File::getFileArray($avatarId);
		if ($avatar)
		{
			$avatarId = (int)$avatar['ID'];
			File::releaseFile($avatarId);
		}
		else
		{
			$avatarId = 0;
		}

		return $avatarId;
	}

	/**
	 * Creates new record and return it.
	 * @param array $fields Fields array.
	 * @return \Bitrix\Main\ORM\Data\AddResult
	 */
	public static function add($fields)
	{
		if (array_key_exists('CHAT_ID', $fields))
		{
			unset($fields['CHAT_ID']);
		}
		if (array_key_exists('AVATAR', $fields))
		{
			$avatarId = self::getAvatarId($fields['AVATAR']);
		}
		else
		{
			$avatarId = 0;
		}

		// first create chat in th IM module
		if (
			isset($fields['TITLE']) &&
			\Bitrix\Main\Loader::includeModule('im')
		)
		{
			$userId = Manager::getUserId();
			$chat = new \CIMChat(0);
			$chatId = $chat->add([
				'TITLE' => $fields['TITLE'],
				'USERS' => [$userId],
				'AVATAR_ID' => $avatarId,
				'OWNER_ID' => $userId,
				'ENTITY_TYPE' => 'LANDING'
			]);
			if ($chatId)
			{
				// welcome message
				\CIMChat::addMessage([
					'FROM_USER_ID' => $userId,
					'SYSTEM' => 'Y',
					'TO_CHAT_ID' => $chatId,
					'MESSAGE' => Loc::getMessage('LANDING_CHAT_WELCOME_CREATE_MESSAGE'),
				]);
				$fields['CHAT_ID'] = $chatId;
				// and create internal chat
				$result = parent::add($fields);
				if ($result->isSuccess())
				{
					\CIMChat::SetChatParams($chatId, [
						'ENTITY_ID' => $result->getId()
					]);
				}
				return $result;
			}
		}

		return parent::add($fields);
	}

	/**
	 * Returns records of table.
	 * @param array $params Params array like ORM style.
	 * @return \Bitrix\Main\DB\Result
	 */
	public static function getList($params = [])
	{
		//@todo: make access filter
		return parent::getList($params);
	}

	/**
	 * Return chat row by id.
	 * @param int $id Chat id.
	 * @return array
	 */
	public static function getRow($id): array
	{
		static $chats = [];

		if (!array_key_exists($id, $chats))
		{
			$res = self::getList([
				'filter' => [
					'ID' => intval($id)
				]
			]);
			$chats[$id] = $res->fetch() ?: [];
		}

		return $chats[$id];
	}

	/**
	 * Updates record.
	 * @param int $id Record key.
	 * @param array $fields Fields array.
	 * @return \Bitrix\Main\Result
	 */
	public static function update($id, $fields = [])
	{
		$chatRow = self::getRow($id);

		if (!$chatRow)
		{
			$result = new \Bitrix\Main\Result;
			$result->addErrors([
				new \Bitrix\Main\Error(
					Loc::getMessage('LANDING_CHAT_ERROR_CHAT_UPDATE'),
					'ERROR_CHAT_UPDATE'
				)
			]);
			return $result;
		}

		$result = parent::update($id, $fields);

		// update IM chat
		if ($result->isSuccess())
		{
			$chat = new \CIMChat(0);
			// title
			if (
				isset($fields['TITLE']) &&
				$chatRow['TITLE'] != $fields['TITLE']
			)
			{
				$chat->rename(
					$chatRow['CHAT_ID'],
					$fields['TITLE'],
					false
				);
			}
			// avatar
			if (
				isset($fields['AVATAR']) &&
				$chatRow['AVATAR'] != $fields['AVATAR']
			)
			{
				$fields['AVATAR'] = self::getAvatarId($fields['AVATAR']);
				if ($fields['AVATAR'])
				{
					File::deletePhysical(
						$chatRow['AVATAR']
					);
					$chat->setAvatarId(
						$chatRow['CHAT_ID'],
						$fields['AVATAR']
					);
				}
			}
		}

		return $result;
	}

	/**
	 * Returns chat members ids.
	 * @param int $chatId Chat id.
	 * @return array
	 */
	public static function getMembersId(int $chatId): array
	{
		$ids = [];

		if ($chatId && \Bitrix\Main\Loader::includeModule('im'))
		{
			$chatRow = self::getRow($chatId);
			$users = \Bitrix\Im\Chat::getUsers($chatRow['CHAT_ID']);
			foreach ($users as $user)
			{
				$ids[] = $user['id'];
			}
		}

		return $ids;
	}

	/**
	 * Is the current user a member of the chat.
	 * @param int $internalId Internal chat id.
	 * @return bool
	 */
	public static function isMember(int $internalId): bool
	{
		$userId = (int)Manager::getUserId();
		if ($userId <= 0 || !self::getRow($internalId))
		{
			return false;
		}

		return in_array($userId, array_map('intval', self::getMembersId($internalId)), true);
	}

	/**
	 * Is the chat bound to the block.
	 * @param int $internalId Internal chat id.
	 * @param int $blockId Block id.
	 * @return bool
	 */
	public static function isBoundToBlock(int $internalId, int $blockId): bool
	{
		return (bool)Binding::getList([
			'select' => ['ID'],
			'filter' => [
				'INTERNAL_CHAT_ID' => $internalId,
				'ENTITY_ID' => $blockId,
				'=ENTITY_TYPE' => Binding::BINDING_TYPE_BLOCK,
			],
			'limit' => 1,
		])->fetch();
	}

	/**
	 * The chat is joined from a block showing it, so it is open to whoever reads a page holding such a block.
	 * @param int $internalId Internal chat id.
	 * @return bool
	 */
	protected static function isShownToCurrentUser(int $internalId): bool
	{
		$blockIds = [];
		$res = Binding::getList([
			'select' => ['ENTITY_ID'],
			'filter' => [
				'INTERNAL_CHAT_ID' => $internalId,
				'=ENTITY_TYPE' => Binding::BINDING_TYPE_BLOCK,
			],
		]);
		while ($row = $res->fetch())
		{
			$blockIds[] = (int)$row['ENTITY_ID'];
		}
		if (!$blockIds)
		{
			return false;
		}

		$res = BlockTable::getList([
			'select' => [
				'LID',
				'SITE_TYPE' => 'LANDING.SITE.TYPE',
			],
			'filter' => [
				'@ID' => $blockIds,
				'=DELETED' => 'N',
				'=LANDING.DELETED' => 'N',
				'=LANDING.SITE.DELETED' => 'N',
			],
		]);
		// the join request carries no scope, while the rights of a page are read in the scope of its site
		$currentScopeId = Type::getCurrentScopeId();
		try
		{
			while ($row = $res->fetch())
			{
				Type::setScope($row['SITE_TYPE']);
				if (
					Type::isScopeEntered((string)$row['SITE_TYPE'])
					&& Rights::hasAccessForLanding($row['LID'], Rights::ACCESS_TYPES['read'])
				)
				{
					return true;
				}
			}
		}
		finally
		{
			if ($currentScopeId === null)
			{
				// setScope() ignores an empty scope, so it cannot give back "no scope"
				Type::clearScope();
			}
			else
			{
				Type::setScope($currentScopeId);
			}
		}

		return false;
	}

	/**
	 * Invite current user to the chat and returns IM chat id.
	 * The user is invited only if a block showing the chat stands on a page the user can read.
	 * @param int $internalId Internal chat id.
	 * @return int IM chat id, or 0 if the chat is not found or not available.
	 */
	public static function joinChat(int $internalId): int
	{
		$chatRow = self::getRow($internalId);
		if (!$chatRow || !\Bitrix\Main\Loader::includeModule('im'))
		{
			return 0;
		}

		$chatId = (int)$chatRow['CHAT_ID'];
		if (self::isMember($internalId))
		{
			return $chatId;
		}
		if (!self::isShownToCurrentUser($internalId))
		{
			return 0;
		}

		$chat = new \CIMChat(0);
		$chat->addUser($chatId, [Manager::getUserId()], false);
		Binding::clearCache($internalId);

		return $chatId;
	}
}
