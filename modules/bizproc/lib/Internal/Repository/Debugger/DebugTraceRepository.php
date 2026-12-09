<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Repository\Debugger;

use Bitrix\Bizproc\Internal\Entity\Debugger\Collections\DebugTraceCollection;
use Bitrix\Bizproc\Internal\Entity\Debugger\DebugTrace;
use Bitrix\Bizproc\Internal\Exception\Debugger\PersistenceException;
use Bitrix\Bizproc\Internal\Model\Debugger\DebugTraceTable;
use Bitrix\Bizproc\Internal\Model\Debugger\EO_DebugTrace_Collection;
use Bitrix\Bizproc\Internal\Repository\Mapper\DebugTraceOrmMapper;
use Bitrix\Bizproc\Public\Provider\Params\DebugTrace\DebugTraceFilter;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\ObjectPropertyException;
use Bitrix\Main\Provider\Params\FilterInterface;
use Bitrix\Main\SystemException;
use Exception;
use Throwable;

final class DebugTraceRepository implements DebugTraceRepositoryInterface
{
	private DebugTraceOrmMapper $debugTraceOrmMapper;

	public function __construct(DebugTraceOrmMapper $debugTraceOrmMapper = new DebugTraceOrmMapper())
	{
		$this->debugTraceOrmMapper = $debugTraceOrmMapper;
	}

	/**
	 * @throws ArgumentException
	 * @throws ObjectPropertyException
	 * @throws SystemException
	 */
	public function findByDebugSessionId(
		int $debugSessionId,
		?int $limit = null,
		?int $offset = null,
		?FilterInterface $filter = null,
		?array $sort = null,
		?array $select = null,
	): DebugTraceCollection
	{
		return $this->getList(
			$limit,
			$offset,
			new DebugTraceFilter(['DEBUG_SESSION_ID' => $debugSessionId]),
			$sort,
			$select
		);
	}

	/**
	 * @throws ArgumentException
	 * @throws ObjectPropertyException
	 * @throws SystemException
	 */
	public function getList(
		?int $limit = null,
		?int $offset = null,
		?FilterInterface $filter = null,
		?array $sort = null,
		?array $select = null,
	): DebugTraceCollection
	{
		$query = DebugTraceTable::query()
			->setSelect($select ?: ['*'])
		;

		if ($limit !== null)
		{
			$query->setLimit($limit);
		}

		if ($offset !== null)
		{
			$query->setOffset($offset);
		}

		if ($filter !== null)
		{
			$query->where($filter->prepareFilter());
		}

		if ($sort !== null)
		{
			$query->setOrder($sort);
		}

		$ormCollection = $query->fetchCollection();
		$traceCollection = new DebugTraceCollection();

		foreach ($ormCollection as $ormModel)
		{
			$traceCollection->add($this->debugTraceOrmMapper->convertFromOrm($ormModel));
		}

		return $traceCollection;
	}

	/**
	 * @throws SystemException
	 * @throws ArgumentException
	 * @throws PersistenceException
	 */
	public function saveCollection(DebugTraceCollection $debugTraceCollection): void
	{
		try
		{
			$ormDebugTraceCollection = new EO_DebugTrace_Collection();
			$identities = [];

			foreach ($debugTraceCollection as $debugTraceEntity)
			{
				$orm = $this->debugTraceOrmMapper->convertToOrm($debugTraceEntity);
				$ormDebugTraceCollection->add($orm);
				if ($debugTraceEntity->isNew() && $debugTraceEntity->getPersistenceToken() !== null)
				{
					$sessionId = (int)$debugTraceEntity->getDebugSessionId();
					$token = $debugTraceEntity->getPersistenceToken();
					if (isset($identities[$sessionId][$token]))
					{
						throw PersistenceException::saveError();
					}
					$identities[$sessionId][$token] = $debugTraceEntity;
				}
			}

			$lastId = 0;
			if ($identities !== [])
			{
				$lastRow = DebugTraceTable::query()->setSelect(['ID'])
					->setOrder(['ID' => 'DESC'])->setLimit(1)->fetch()
				;
				$lastId = (int)($lastRow['ID'] ?? 0);
			}
			$result = $ormDebugTraceCollection->save(true);
		}
		catch (PersistenceException $exception)
		{
			throw $exception;
		}
		catch (Throwable $exception)
		{
			throw PersistenceException::saveError($exception);
		}

		if (!$result->isSuccess())
		{
			throw PersistenceException::saveError()->setResult($result);
		}

		foreach ($identities as $sessionId => $traces)
		{
			$tokenPattern = '/^\{"' . preg_quote(DebugTrace::PERSISTENCE_TOKEN_CONTEXT_KEY, '/')
				. '":"([a-f0-9]{32})"/';
			$rows = DebugTraceTable::query()
				->setSelect(['ID', 'CONTEXT'])
				->where('ID', '>', $lastId)
				->where('DEBUG_SESSION_ID', $sessionId)
				->setOrder(['ID' => 'ASC'])
				->exec()
			;
			$found = [];
			while ($row = $rows->fetch())
			{
				if (preg_match($tokenPattern, (string)$row['CONTEXT'], $match) !== 1)
				{
					continue;
				}
				$token = $match[1];
				if (!isset($traces[$token]))
				{
					continue;
				}
				if (isset($found[$token]))
				{
					throw PersistenceException::saveError();
				}
				$found[$token] = (int)$row['ID'];
			}
			if (count($found) !== count($traces))
			{
				throw PersistenceException::saveError();
			}
			foreach ($found as $token => $id)
			{
				$traces[$token]->setId($id);
			}
		}
	}

	/**
	 * @throws SystemException
	 * @throws ArgumentException
	 * @throws PersistenceException
	 */
	public function save(DebugTrace $debugTraceEntity): void
	{
		try
		{
			$ormObject = $this->debugTraceOrmMapper->convertToOrm($debugTraceEntity);
			$result = $ormObject->save();
		}
		catch (PersistenceException $exception)
		{
			throw $exception;
		}
		catch (Throwable $exception)
		{
			throw PersistenceException::saveError($exception);
		}

		if (!$result->isSuccess())
		{
			throw PersistenceException::saveError()->setResult($result);
		}

		$debugTraceEntity->setId($result->getId());
	}

	/**
	 * @throws ObjectPropertyException
	 * @throws SystemException
	 * @throws ArgumentException
	 */
	public function deleteByDebugSessionId(int $debugSessionId): void
	{
		DebugTraceTable::deleteByFilter([
			'=DEBUG_SESSION_ID' => $debugSessionId,
		]);
	}

	/**
	 * @throws ObjectPropertyException
	 * @throws SystemException
	 * @throws ArgumentException
	 * @throws Exception
	 */
	public function delete(int $id): void
	{
		$debugTraceEntity = $this->first($id);

		if ($debugTraceEntity === null || $debugTraceEntity->isNew())
		{
			throw PersistenceException::deleteError();
		}

		$result = DebugTraceTable::delete($debugTraceEntity->getId());

		if (!$result->isSuccess())
		{
			throw PersistenceException::deleteError();
		}
	}

	/**
	 * @throws ArgumentException
	 * @throws ObjectPropertyException
	 * @throws SystemException
	 */
	public function first(int $id): ?DebugTrace
	{
		$ormModel = DebugTraceTable::query()
			->where('ID', $id)
			->fetchObject()
		;

		return $ormModel ? $this->debugTraceOrmMapper->convertFromOrm($ormModel) : null;
	}
}
