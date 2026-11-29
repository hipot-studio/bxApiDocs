<?php

declare(strict_types=1);

namespace Bitrix\Vote\Service;

use Bitrix\Main\Analytics\AnalyticsEvent;
use Bitrix\Main\Application;
use Bitrix\Main\Config\Feature;
use Bitrix\Main\Config\Option;
use Bitrix\Main\DB\Connection;
use Bitrix\Main\DB\SqlQueryException;
use Bitrix\Main\ORM\Query\Query;
use Bitrix\Main\ORM\Query\Result;
use Bitrix\Main\SystemException;
use Bitrix\Main\Type\DateTime;
use Bitrix\Vote\Attach;
use Bitrix\Vote\Attachment\ImMessageConnector;
use Bitrix\Vote\Config\Feature\PollsLifecycleFlag;
use Bitrix\Vote\EventTable;
use Bitrix\Vote\Integration\Main\IsolatedPgsqlConnection;
use Bitrix\Vote\Model\AuthorResultViewTable;
use Bitrix\Vote\User;
use Bitrix\Vote\VoteTable;

class AuthorResultViewService
{
	private const BOUNDARY = 'author_result_view_boundary_attach_id';

	private ?Connection $recordConnection = null;

	public function record(Attach $attach, int $userId): void
	{
		if (!Feature::isEnabled(PollsLifecycleFlag::class) || !$this->isNewImAttach($attach) || $userId <= 0)
		{
			return;
		}

		$claimed = false;
		$voteId = (int)$attach->getVoteId();
		try
		{
			if ((int)$attach['AUTHOR_ID'] === $userId && $this->hasExistingClaim($voteId, $userId))
			{
				return;
			}
		}
		catch (\Throwable)
		{
			// A failed lookup is a miss, never proof of a durable claim.
		}
		$user = User::loadFromId($userId);
		$pool = Application::getInstance()->getConnectionPool();
		// A replica neither takes the locks nor sees the latest claim.
		$pool->useMasterOnly(true);
		try
		{
			if (!$user->lock($voteId))
			{
				return;
			}
			$transactionStarted = false;
			try
			{
				$parameters = ['options' => 0];
				if (Application::getConnection()->getType() === 'pgsql')
				{
					$parameters['className'] = IsolatedPgsqlConnection::class;
				}
				$this->recordConnection = $pool->cloneConnection('default', 'vote_author_result_view', $parameters);
				if ($this->recordConnection->getType() === 'mysql')
				{
					$this->recordConnection->queryExecute('SET autocommit = 1');
					$this->recordConnection->queryExecute('SET SESSION innodb_lock_wait_timeout = 1');
				}
				elseif ($this->recordConnection->getType() === 'pgsql')
				{
					if (
						!function_exists('pg_transaction_status')
						|| pg_transaction_status($this->recordConnection->getResource()) !== PGSQL_TRANSACTION_IDLE
					)
					{
						return;
					}
					$this->recordConnection->queryExecute("SET lock_timeout = '1s'");
				}
				else
				{
					return;
				}
				$this->recordConnection->startTransaction();
				$transactionStarted = true;
				$vote = $this->readVote($voteId);
				if (
					!$vote || (int)$vote['AUTHOR_ID'] !== $userId
					|| $vote['ACTIVE'] !== 'Y' || $vote['LAMP'] !== 'green'
					|| !($vote['DATE_END'] instanceof DateTime) || $vote['DATE_END']->getTimestamp() <= time()
					|| $this->hasVoted($voteId, $userId)
				)
				{
					return;
				}
				$claimed = $this->claim($voteId, $userId, 'view_attempted');
				$this->recordConnection->commitTransaction();
				$transactionStarted = false;
			}
			finally
			{
				try
				{
					if ($transactionStarted)
					{
						$this->recordConnection->rollbackTransaction();
					}
				}
				finally
				{
					$user->unlock($voteId);
				}
			}
		}
		catch (SqlQueryException $exception)
		{
			if (!$this->isLockConflict($exception))
			{
				throw $exception;
			}

			// A competing transaction holds the poll or the pair: the view stays unclaimed, a later view may claim it.
			return;
		}
		finally
		{
			$this->recordConnection?->disconnect();
			$this->recordConnection = null;
			$pool->useMasterOnly(false);
		}

		if ($claimed)
		{
			try
			{
				$this->sendEvent($voteId);
			}
			catch (\Throwable)
			{
				// The claim is permanent: delivery failure is deliberately never retried.
			}
		}
	}

	/** Called under the existing User lock before removing an IM author's accepted ballot. */
	public function markBeforeRecall(Attach $attach, int $userId): void
	{
		if (!$this->isNewImAttach($attach) || $userId <= 0)
		{
			return;
		}
		$voteId = (int)$attach->getVoteId();
		$vote = $this->readVote($voteId);
		if ($vote && (int)$vote['AUTHOR_ID'] === $userId && $this->hasVoted($voteId, $userId))
		{
			// A failed write must prevent recall: otherwise history would be irretrievably lost.
			$this->claim($voteId, $userId, 'already_voted');
		}
	}

	protected function sendEvent(int $voteId): void
	{
		(new AnalyticsEvent('view_poll_results', 'im', 'polls'))
			->setType('author_before_vote')
			->setP3('pollId_' . $voteId)
			->setUserId(0)
			->setUserAgent('')
			->send()
		;
	}

	/** Lock wait timeout and deadlock of MySQL, lock_not_available and deadlock_detected of PostgreSQL. */
	private function isLockConflict(SqlQueryException $exception): bool
	{
		$message = (string)$exception->getDatabaseMessage();

		return preg_match('/^\((1205|1213)\)/', $message) === 1
			|| preg_match('/ERROR:\s*(55P03|40P01):/i', $message) === 1;
	}

	private function isNewImAttach(Attach $attach): bool
	{
		$boundary = Option::get('vote', self::BOUNDARY, '');

		return $attach->getConnector() instanceof ImMessageConnector
			&& preg_match('/^(0|[1-9][0-9]*)$/D', $boundary) === 1
			&& $attach->getAttachId() > (int)$boundary;
	}

	private function readVote(int $voteId): ?array
	{
		$query = VoteTable::query()
			->setSelect(['ID', 'AUTHOR_ID', 'ACTIVE', 'DATE_END'])
			->where('ID', $voteId)
		;
		$vote = $this->readCurrent($query)->fetch();
		if (!$vote)
		{
			return null;
		}
		// LAMP joins the channel shared by all IM polls: MySQL would lock it as well in a locking read.
		$state = $this->read(VoteTable::query()->setSelect(['LAMP'])->where('ID', $voteId))->fetch();

		return $state ? $vote + ['LAMP' => $state['LAMP']] : null;
	}

	protected function hasVoted(int $voteId, int $userId): bool
	{
		$query = EventTable::query()
			->setSelect(['ID'])
			->where('VOTE_ID', $voteId)
			->where('USER.AUTH_USER_ID', $userId)
			->where('VALID', 'Y')
			->setLimit(1)
		;

		if ($this->recordConnection !== null)
		{
			return (bool)(new Result($query, $this->recordConnection->query($query->getQuery())))->fetch();
		}

		return (bool)$this->readCurrent($query)->fetch();
	}

	protected function hasExistingClaim(int $voteId, int $userId): bool
	{
		return (bool)AuthorResultViewTable::query()
			->setSelect(['VOTE_ID'])
			->where('VOTE_ID', $voteId)
			->where('AUTHOR_ID', $userId)
			->setLimit(1)
			->fetch()
		;
	}

	private function claim(int $voteId, int $userId, string $kind): bool
	{
		$data = [
			'VOTE_ID' => $voteId,
			'AUTHOR_ID' => $userId,
			'KIND' => $kind,
			'CREATED_AT' => new DateTime(),
		];
		if ($this->recordConnection !== null)
		{
			// No locking read of the absent pair: on MySQL it takes a gap lock, and two first views of polls
			// in one gap of the ledger would deadlock on their inserts. The primary key decides alone.
			$this->insertViewClaim($this->recordConnection, $data);

			return $this->recordConnection->getAffectedRowsCount() > 0;
		}
		$query = AuthorResultViewTable::query()
			->setSelect(['VOTE_ID'])
			->where('VOTE_ID', $voteId)
			->where('AUTHOR_ID', $userId)
		;
		if ($this->readCurrent($query)->fetch())
		{
			return false;
		}
		$result = AuthorResultViewTable::add($data);
		if (!$result->isSuccess())
		{
			throw new SystemException('Cannot preserve author result view history');
		}

		return true;
	}

	/** Writes the pair unless it is already there; the caller reads the affected rows of the connection. */
	protected function insertViewClaim(Connection $connection, array $data): void
	{
		$helper = $connection->getSqlHelper();
		$tableName = AuthorResultViewTable::getTableName();
		[$columns, $values] = $helper->prepareInsert($tableName, $data);
		$connection->queryExecute(
			$helper->getInsertIgnore($tableName, ' (' . $columns . ')', ' VALUES (' . $values . ')'),
		);
	}

	private function readCurrent(Query $query): Result
	{
		$connection = $this->recordConnection ?? Application::getConnection();
		$sql = $query->getQuery() . ' FOR UPDATE';
		if ($connection->getType() === 'pgsql')
		{
			$sql .= ' OF ' . $connection->getSqlHelper()->quote($query->getInitAlias());
		}

		return $this->queryMaster($query, $connection, $sql);
	}

	private function read(Query $query): Result
	{
		$connection = $this->recordConnection ?? Application::getConnection();

		return $this->queryMaster($query, $connection, $query->getQuery());
	}

	private function queryMaster(Query $query, Connection $connection, string $sql): Result
	{
		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			return new Result($query, $connection->query($sql));
		}
		finally
		{
			$pool->useMasterOnly(false);
		}
	}
}
