<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Internal\Repository;

use Bitrix\Intranet\Internal\Entity\AnnualSummary;
use Bitrix\Intranet\Internal\Model\AnnualSummaryTable;
use Bitrix\Intranet\Internal\Model\EO_AnnualSummary;
use Bitrix\Intranet\Internal\Entity\AnnualSummary\SummaryInterface;
use Bitrix\Main\Application;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\Entity\EntityCollection;
use Bitrix\Main\ObjectPropertyException;
use Bitrix\Main\ObjectNotFoundException;
use Bitrix\Main\SystemException;

class AnnualSummaryRepository
{
	private const WRITE_BATCH_SIZE = 500;

	/**
	 * @throws ArgumentException
	 * @throws ObjectPropertyException
	 * @throws SystemException
	 */
	public function getByName(int $userId, string $name): SummaryInterface
	{
		$model = AnnualSummaryTable::query()
			->where('USER_ID', $userId)
			->where('NAME', $name)
			->setCacheTtl(86400 * 30) // 30 days
			->fetchObject()
		;
		
		if ($model === null)
		{
			throw new ObjectNotFoundException('Annual summary is unavailable.');
		}

		return $this->convertToEntity($model);
	}

	public function findByUserId(int $userId): AnnualSummary\SummaryCollection
	{
		$rows = AnnualSummaryTable::query()
			->setSelect(['NAME', 'TOTAL'])
			->where('USER_ID', $userId)
			->exec()
		;
		$summaries = [];
		while ($row = $rows->fetch())
		{
			$code = (string)$row['NAME'];
			$summaries[$code] = new AnnualSummary\Summary($userId, $code, (int)$row['TOTAL']);
		}

		return new AnnualSummary\SummaryCollection(...array_values($summaries));
	}

	public function has(int $userId): bool
	{
		return AnnualSummaryTable::query()
			->setSelect(['ID'])
			->where('USER_ID', $userId)
			->setLimit(1)
			->fetch() !== false
		;
	}

	/**
	 * @throws SystemException
	 */
	public function save(SummaryInterface $entity): void
	{
		$helper = Application::getConnection()->getSqlHelper();
		
		$sql = $helper->prepareMerge(
			AnnualSummaryTable::getTableName(),
			['USER_ID', 'NAME'],
			[
				'USER_ID' => $entity->getUserId(),
				'NAME' => $entity->getId(),
				'TOTAL' => $entity->getTotal(),
			],
			['TOTAL' => $entity->getTotal()],
		);
		Application::getConnection()->query($sql[0]);
		AnnualSummaryTable::cleanCache();
	}

	public function saveCollection(EntityCollection $collection): void
	{
		$rows = [];
		foreach ($collection->getIterator() as $entity)
		{
			$rows[] = [
				'USER_ID' => $entity->getUserId(),
				'NAME' => $entity->getId(),
				'TOTAL' => $entity->getTotal(),
			];
		}

		if (empty($rows))
		{
			return;
		}

		$connection = Application::getConnection();
		$helper = $connection->getSqlHelper();
		foreach (array_chunk($rows, self::WRITE_BATCH_SIZE) as $batch)
		{
			$sql = $helper->prepareMergeValues(
				AnnualSummaryTable::getTableName(),
				['USER_ID', 'NAME'],
				$batch,
				['TOTAL'],
			);
			$connection->query($sql);
		}

		AnnualSummaryTable::cleanCache();
	}

	/**
	 * @throws ArgumentException
	 * @throws ObjectPropertyException
	 * @throws SystemException
	 */
	public function findByIdAndUserId(string $id, int $userId): ?SummaryInterface
	{
		$model = AnnualSummaryTable::query()
			->where('USER_ID', $userId)
			->where('NAME', $id)
			->setCacheTtl(86400 * 30) // 30 days
			->fetchObject()
		;

		if (!$model)
		{
			return null;
		}

		return $this->convertToEntity($model);
	}

	private function convertToOrm(SummaryInterface $entity): EO_AnnualSummary
	{
		return AnnualSummaryTable::createObject()
			->setUserId($entity->getUserId())
			->setName($entity->getId())
			->setTotal($entity->getTotal())
		;
	}

	private function convertToEntity(EO_AnnualSummary $model): SummaryInterface
	{
		return new AnnualSummary\Summary($model->getUserId(), $model->getName(), $model->getTotal());
	}
}
