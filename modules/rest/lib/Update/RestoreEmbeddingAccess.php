<?php

declare(strict_types=1);

namespace Bitrix\Rest\Update;

use Bitrix\Main\Loader;
use Bitrix\Main\ORM\Fields\Relations\Reference;
use Bitrix\Main\ORM\Query\Join;
use Bitrix\Main\ORM\Query\Query;
use Bitrix\Main\Update\Stepper;
use Bitrix\Rest\Internal\Model\EmbeddingAccessTable;
use Bitrix\Rest\Internal\Service\Embedding\EmbeddingAccessSynchronizer;
use Bitrix\Rest\Internal\Service\Embedding\EmbeddingOwnerResolver;
use Bitrix\Rest\PlacementTable;

final class RestoreEmbeddingAccess extends Stepper
{
	protected static $moduleId = 'rest';

	private const STEP = 50;

	public function __construct(
		private readonly EmbeddingAccessSynchronizer $synchronizer = new EmbeddingAccessSynchronizer(),
	)
	{
	}

	public function execute(array &$option): bool
	{
		if (!Loader::includeModule('rest'))
		{
			return self::FINISH_EXECUTION;
		}

		if (!isset($option['maxId']))
		{
			$option['lastId'] = 0;
			$option['maxId'] = $this->getMaxId();
		}

		$lastId = (int)$option['lastId'];
		$maxId = (int)$option['maxId'];
		if ($lastId >= $maxId)
		{
			return self::FINISH_EXECUTION;
		}

		$appIdByEmbeddingId = [];
		foreach ($this->getRows($lastId) as $row)
		{
			$appId = EmbeddingOwnerResolver::resolveAppId($row);
			if ($appId !== null)
			{
				$appIdByEmbeddingId[(int)$row['ID']] = $appId;
			}
		}

		if (!empty($appIdByEmbeddingId))
		{
			$this->synchronizer->syncApplicationEmbeddings($appIdByEmbeddingId);
		}

		$lastId += self::STEP;
		$option['lastId'] = $lastId;
		$option['steps'] = min($lastId, $maxId);
		$option['count'] = $maxId;

		return $lastId >= $maxId ? self::FINISH_EXECUTION : self::CONTINUE_EXECUTION;
	}

	private function getMaxId(): int
	{
		$row = PlacementTable::query()
			->addSelect(Query::expr('MAX_ID')->max('ID'))
			->fetch()
		;

		return (int)($row['MAX_ID'] ?? 0);
	}

	private function getRows(int $lastId): array
	{
		return PlacementTable::query()
			->registerRuntimeField(
				(new Reference(
					'EMBEDDING_ACCESS',
					EmbeddingAccessTable::class,
					Join::on('this.ID', 'ref.EMBEDDING_ID'),
				))->configureJoinType(Join::TYPE_LEFT),
			)
			->setSelect(EmbeddingOwnerResolver::OWNER_SELECT)
			->whereBetween('ID', $lastId + 1, $lastId + self::STEP)
			->where('APP_ID', '>', 0)
			->whereNull('EMBEDDING_ACCESS.EMBEDDING_ID')
			->setOrder(['ID' => 'ASC'])
			->fetchAll()
		;
	}
}
