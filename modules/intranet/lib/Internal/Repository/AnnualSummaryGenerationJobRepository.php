<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Internal\Repository;

use Bitrix\Intranet\Internal\Entity\AnnualSummary\GenerationJob;
use Bitrix\Intranet\Internal\Entity\AnnualSummary\GenerationJobCollection;
use Bitrix\Intranet\Internal\Model\AnnualSummaryGenerationBatchTable;
use Bitrix\Intranet\Internal\Repository\Mapper\AnnualSummaryGenerationJobMapper;
use Bitrix\Main\Repository\Exception\PersistenceException;
use Bitrix\Main\Repository\RepositoryInterface;

final class AnnualSummaryGenerationJobRepository implements RepositoryInterface
{
	public function __construct(
		private readonly AnnualSummaryGenerationJobMapper $mapper = new AnnualSummaryGenerationJobMapper(),
	)
	{
	}

	/** @param list<int> $ids */
	public function getByIds(array $ids): GenerationJobCollection
	{
		$jobs = new GenerationJobCollection();
		if ($ids === [])
		{
			return $jobs;
		}
		$query = AnnualSummaryGenerationBatchTable::query()->setSelect(['ID', 'USER_ID', 'CARD_TYPE', 'STATUS'])
			->whereIn('ID', $ids)->setOrder(['ID' => 'ASC'])
		;
		$result = $query->exec();
		while ($model = $result->fetchObject())
		{
			$jobs->add($this->mapper->convertFromOrm($model));
		}

		return $jobs;
	}

	public function save(GenerationJob $job): void
	{
		try
		{
			$result = $this->mapper->convertToOrm($job)->save();
			if (!$result->isSuccess())
			{
				throw new PersistenceException('Generation job could not be saved.', errors: $result->getErrors());
			}
		}
		catch (PersistenceException $exception)
		{
			throw $exception;
		}
		catch (\Throwable $exception)
		{
			throw new PersistenceException('Generation job could not be saved.', $exception);
		}
	}

	public function create(int $userId, string $cardType): GenerationJob
	{
		try
		{
			$model = AnnualSummaryGenerationBatchTable::createObject()
				->setUserId($userId)
				->setCardType($cardType)
				->setStatus(GenerationJob::PENDING)
			;
			$result = $model->save();
			if (!$result->isSuccess())
			{
				throw new PersistenceException('Generation job could not be created.', errors: $result->getErrors());
			}

			return $this->mapper->convertFromOrm($model);
		}
		catch (PersistenceException $exception)
		{
			throw $exception;
		}
		catch (\Throwable $exception)
		{
			throw new PersistenceException('Generation job could not be created.', $exception);
		}
	}
}
