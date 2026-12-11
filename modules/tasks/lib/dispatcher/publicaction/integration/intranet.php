<?php
/**
 * Bitrix Framework
 * @package bitrix
 * @subpackage tasks
 * @copyright 2001-2016 Bitrix
 *
 * @access private
 *
 * Each method you put here you`ll be able to call as ENTITY_NAME.METHOD_NAME via AJAX and\or REST, so be careful.
 */

namespace Bitrix\Tasks\Dispatcher\PublicAction\Integration;

use Bitrix\Main;
use Bitrix\Tasks\Util\User;
use Bitrix\Tasks\Dispatcher\PublicAction;
use Bitrix\Tasks\Integration\SocialNetwork;

/**
 * Class Intranet
 *
 * @package Bitrix\Tasks\Dispatcher\PublicAction\Integration
 */
final class Intranet extends PublicAction
{
	/**
	 * @param array $userIds
	 * @return array|false
	 * @throws Main\LoaderException
	 */
	public static function absence(array $userIds): array|false
	{
		$normalizedIds = [];
		foreach ($userIds as $userId)
		{
			if (is_int($userId))
			{
				if ($userId > 0)
				{
					$normalizedIds[$userId] = $userId;
				}

				continue;
			}

			if (!is_string($userId) || preg_match('/^[1-9][0-9]*$/D', $userId) !== 1)
			{
				continue;
			}

			if (
				strlen($userId) > strlen((string)PHP_INT_MAX)
				|| (
					strlen($userId) === strlen((string)PHP_INT_MAX)
					&& strcmp($userId, (string)PHP_INT_MAX) > 0
				)
			)
			{
				continue;
			}

			$normalizedIds[(int)$userId] = (int)$userId;
		}

		if ($normalizedIds === [])
		{
			return User::isAbsence([]);
		}

		$visibleIds = [];
		foreach (array_chunk(array_values($normalizedIds), 300) as $chunk)
		{
			foreach (SocialNetwork\User::getVisibleUserIds($chunk) as $visibleId)
			{
				$visibleIds[$visibleId] = $visibleId;
			}
		}

		return User::isAbsence(array_values($visibleIds));
	}
}
