<?php

declare(strict_types=1);

namespace Bitrix\MessageService\Update;

use Bitrix\Main\ORM\Fields\Relations\Reference;
use Bitrix\Main\ORM\Query\Join;
use Bitrix\Main\Update\Stepper;
use Bitrix\MessageService\Internal\Entity\RestAppLangTable;
use Bitrix\MessageService\Internal\Entity\RestAppTable;

final class RestAppLangOrphanCleaner extends Stepper
{
	private const STEP_LIMIT = 500;

	protected static $moduleId = 'messageservice';

	public function execute(array &$option): bool
	{
		$lastId = (int)($option['lastId'] ?? 0);

		$rows = RestAppLangTable::query()
			->setSelect(['ID'])
			->registerRuntimeField(
				new Reference(
					'PROVIDER',
					RestAppTable::class,
					Join::on('this.APP_ID', 'ref.ID'),
					['join_type' => Join::TYPE_LEFT],
				),
			)
			->where('ID', '>', $lastId)
			->whereNull('PROVIDER.ID')
			->setOrder(['ID' => 'ASC'])
			->setLimit(self::STEP_LIMIT)
			->fetchAll()
		;
		$ids = array_map('intval', array_column($rows, 'ID'));

		if ($ids === [])
		{
			return self::FINISH_EXECUTION;
		}

		foreach ($ids as $id)
		{
			RestAppLangTable::delete($id);
		}

		$option['lastId'] = max($ids);

		return self::CONTINUE_EXECUTION;
	}
}
