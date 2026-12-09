<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Service\Catalog\NewApps;

use Bitrix\Main\Type\DateTime;
use Bitrix\Main\Update\Stepper;
use Bitrix\Main\UserTable;
use Bitrix\Vibecodeconnector\Internal\Model\Catalog\CatalogItemTable;

/**
 * Writes a date outside the "new" window into the pairs that existed when the fill started, so old
 * applications never turn new on the first live event. Only missing dates are written: a date an
 * event recorded first is kept. Users and items created later are left to their live events.
 *
 * The cursor is the last written pair: every pair of a lower user and the pairs of the cursor user
 * up to the cursor item are written. A user is done once its item cursor reaches the item bound.
 */
final class AvailabilityHistoryFill extends Stepper
{
	private const PAGES_PER_STEP = 20;
	private const HISTORY_AGE = 31 * 86400;

	protected static $moduleId = 'vibecodeconnector';

	public function __construct(
		private readonly int $pagesPerStep = self::PAGES_PER_STEP,
		private readonly AvailabilityProjector $projector = new AvailabilityProjector(),
	)
	{
	}

	public function execute(array &$option): bool
	{
		if (!isset($option['maxItemId']))
		{
			$option['historicalTimestamp'] = time() - self::HISTORY_AGE;
			$option['maxUserId'] = (int)(UserTable::query()->setSelect(['ID'])->setOrder(['ID' => 'DESC'])
				->setLimit(1)->fetch()['ID'] ?? 0);
			$option['maxItemId'] = (int)(CatalogItemTable::query()->setSelect(['ID'])->setOrder(['ID' => 'DESC'])
				->setLimit(1)->fetch()['ID'] ?? 0);
			$option['userId'] = 0;
			$option['itemId'] = 0;
		}

		$maxItemId = (int)$option['maxItemId'];
		$historicalDate = DateTime::createFromTimestamp((int)$option['historicalTimestamp']);
		$userId = (int)$option['userId'];
		$itemId = (int)$option['itemId'];
		for ($page = 0; $page < $this->pagesPerStep; $page++)
		{
			if ($userId === 0 || $itemId >= $maxItemId)
			{
				$nextUserId = $maxItemId > 0 ? $this->findNextUserId($userId, (int)$option['maxUserId']) : null;
				if ($nextUserId === null)
				{
					return self::FINISH_EXECUTION;
				}
				$userId = $nextUserId;
				$itemId = 0;
			}

			$itemId = $this->projector->projectUserPage($userId, $itemId, $maxItemId, $historicalDate) ?? $maxItemId;
			$option['userId'] = $userId;
			$option['itemId'] = $itemId;
		}

		return self::CONTINUE_EXECUTION;
	}

	private function findNextUserId(int $afterUserId, int $maxUserId): ?int
	{
		$row = UserTable::query()
			->setSelect(['ID'])
			->where('ACTIVE', 'Y')
			->where('IS_REAL_USER', 'Y')
			->where('ID', '>', $afterUserId)
			->where('ID', '<=', $maxUserId)
			->setOrder(['ID' => 'ASC'])
			->setLimit(1)
			->fetch()
		;

		return is_array($row) ? (int)$row['ID'] : null;
	}
}
