<?php

declare(strict_types=1);

namespace Bitrix\Mobile\Internal\Service\Marketing\Fact;

use Bitrix\Main\Type\DateTime;
use Bitrix\Mobile\Internal\Integration\Main\UserOptionReader;

/**
 * The first opening of the screen "log in from a computer", kept in an option of the user as a unix
 * time. The screen belongs to the application, so the option is the whole source of the fact: a user
 * without a record has not opened the screen, and a read that fails throws what it met.
 */
final class GoToWebScreenStorage
{
	public const OPTION_CATEGORY = 'mobile';
	public const OPTION_NAME = 'marketing_go_to_web_opened';

	/** @var \Closure(int[]): array<int, string> userIds => the stored values, serialized */
	private readonly \Closure $readOptions;

	/** @var \Closure(int): mixed userId => the stored value, unserialized */
	private readonly \Closure $getOption;

	/** @var \Closure(int, int): bool (userId, timestamp) => whether it was written */
	private readonly \Closure $setOption;

	public function __construct(
		?\Closure $readOptions = null,
		?\Closure $getOption = null,
		?\Closure $setOption = null,
	)
	{
		$this->readOptions = $readOptions ?? static fn(array $userIds): array => UserOptionReader::read(
			$userIds,
			self::OPTION_CATEGORY,
			self::OPTION_NAME,
		);
		$this->getOption = $getOption ?? static fn(int $userId): mixed => \CUserOptions::GetOption(
			self::OPTION_CATEGORY,
			self::OPTION_NAME,
			null,
			$userId,
		);
		$this->setOption = $setOption ?? static function (int $userId, int $timestamp): bool {
			return (bool)\CUserOptions::SetOption(self::OPTION_CATEGORY, self::OPTION_NAME, $timestamp, false, $userId);
		};
	}

	/**
	 * Keeps the moment of the first opening; a later opening leaves it as it was.
	 *
	 * @return bool false when the opening is already recorded or nothing could be written
	 */
	public function record(int $userId, DateTime $at): bool
	{
		if ($userId <= 0 || self::isMoment(($this->getOption)($userId)))
		{
			return false;
		}

		return ($this->setOption)($userId, $at->getTimestamp());
	}

	/**
	 * @param array<int|string> $userIds
	 * @return array<int, bool> every user of the pack, true for the one who has opened the screen
	 */
	public function getOpened(array $userIds): array
	{
		$userIds = array_values(array_unique(array_map('intval', $userIds)));
		if ($userIds === [])
		{
			return [];
		}

		$stored = ($this->readOptions)($userIds);

		$opened = [];
		foreach ($userIds as $userId)
		{
			$opened[$userId] = isset($stored[$userId])
				&& self::isMoment(unserialize($stored[$userId], ['allowed_classes' => false]))
			;
		}

		return $opened;
	}

	private static function isMoment(mixed $value): bool
	{
		return is_numeric($value) && (int)$value > 0;
	}
}
