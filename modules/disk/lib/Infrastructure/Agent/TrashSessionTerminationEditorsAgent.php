<?php

declare(strict_types=1);

namespace Bitrix\Disk\Infrastructure\Agent;

use Bitrix\Disk\Internal\Service\Trash\TrashSessionTerminator;
use Bitrix\Main\DI\ServiceLocator;

/**
 * Ends the editors of the folders a restore left in the trash which the pass right after the response did not get to
 * look up in its budget: put to run at once, it looks them up in a budget of its own and ends what it finds, once.
 * The folders stay with the agent of the job, which walks them anyway, see TrashSessionTerminationJobAgent.
 */
final class TrashSessionTerminationEditorsAgent
{
	/**
	 * Folders in the name of one agent. The whole name is a key of the index on the name, and PostgreSQL refuses a key
	 * of a B-tree over about 2.7 KB: a hundred ids keep the name about 1.2 KB long at most.
	 */
	public const PORTION_SIZE = 100;

	/**
	 * @param int[] $folderIds
	 */
	public static function schedule(array $folderIds): void
	{
		foreach (array_chunk(self::normalize($folderIds), self::PORTION_SIZE) as $portion)
		{
			\CAgent::AddAgent(
				self::getName($portion),
				'disk',
				'N',
				TrashSessionTerminationJobAgent::CONTINUATION_INTERVAL,
				next_exec: \ConvertTimeStamp(time() + \CTimeZone::GetOffset(), 'FULL'),
				existError: false,
			);
		}
	}

	/**
	 * @param int[] $folderIds
	 */
	public static function run(array $folderIds): string
	{
		$folderIds = self::normalize($folderIds);
		if ($folderIds !== [])
		{
			ServiceLocator::getInstance()
				->get(TrashSessionTerminator::class)
				->terminateEditorsLeftInTrash($folderIds)
			;
		}

		return '';
	}

	/**
	 * @param int[] $folderIds
	 */
	public static function getName(array $folderIds): string
	{
		return self::class . '::run([' . implode(', ', self::normalize($folderIds)) . ']);';
	}

	/**
	 * @return int[] positive ids, the name is evaluated as code
	 */
	private static function normalize(array $folderIds): array
	{
		return array_values(array_unique(array_filter(
			array_map('intval', $folderIds),
			static fn(int $id): bool => $id > 0,
		)));
	}
}
