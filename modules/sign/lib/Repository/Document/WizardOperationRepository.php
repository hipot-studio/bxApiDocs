<?php

namespace Bitrix\Sign\Repository\Document;

use Bitrix\Main;
use Bitrix\Main\DB\DuplicateEntryException;
use Bitrix\Main\DB\TransactionException;
use Bitrix\Main\ORM\Query\Query;
use Bitrix\Sign\Internal\Document\WizardOperationDocumentTable;
use Bitrix\Sign\Internal\Document\WizardOperationTable;
use Bitrix\Sign\Type\DateTime;

class WizardOperationRepository
{
	private const CLAIM_SCAN_PAGE_SIZE = 20;
	private const CLAIM_SCAN_TIME_BUDGET_SECONDS = 1.0;
	public const BRANCH_SIGNING = 'signing';
	public const BRANCH_HAND_OUT = 'handOut';
	public const ERROR_LEASE_STALE = 'SIGN_WIZARD_OPERATION_LEASE_STALE';
	public const ERROR_BRANCH_TERMINAL = 'SIGN_WIZARD_OPERATION_BRANCH_TERMINAL';
	public const ERROR_DOCUMENT_TERMINAL = 'SIGN_WIZARD_OPERATION_DOCUMENT_TERMINAL';

	/**
	 * The caller owns the acceptance transaction and document row locks.
	 *
	 * @param array<string, mixed> $fields
	 * @param list<int> $documentIds
	 */
	public function accept(array $fields, array $documentIds): Main\Result
	{
		try
		{
			$add = $this->addOperationWithConflictIsolation($fields);
		}
		catch (DuplicateEntryException $exception)
		{
			$existing = $this->findByAuthorAndRequestId((int)$fields['createdById'], (string)$fields['requestId']);
			if ($existing === null)
			{
				throw $exception;
			}

			return (new Main\Result())->setData(['operation' => $existing]);
		}
		if (!$add->isSuccess())
		{
			return $add;
		}
		$operationId = (int)$add->getId();
		foreach ($documentIds as $position => $documentId)
		{
			$link = WizardOperationDocumentTable::add([
				'WIZARD_OPERATION_ID' => $operationId,
				'DOCUMENT_ID' => $documentId,
				'POSITION' => $position,
				'SIGNING_STATE' => $fields['signingState'],
				'CONTEXT_HASH' => $fields['contextHashes'][$documentId] ?? null,
				'ATTEMPT_COUNT' => 0,
			]);
			if (!$link->isSuccess())
			{
				return $link;
			}
		}

		return (new Main\Result())->setData(['operation' => [
			'id' => $operationId,
			'documentIds' => $documentIds,
		] + $fields]);
	}

	/** @param array<string, mixed> $fields */
	private function addOperationWithConflictIsolation(array $fields): Main\ORM\Data\AddResult
	{
		$connection = WizardOperationTable::getEntity()->getConnection();
		$isPostgreSql = $connection->getType() === 'pgsql';
		if ($isPostgreSql)
		{
			$connection->startTransaction();
		}
		try
		{
			$result = WizardOperationTable::add([
				'CREATED_BY' => $fields['createdById'],
				'REQUEST_ID' => $fields['requestId'],
				'PAYLOAD_HASH' => $fields['payloadHash'],
				'SIGNER_IDS' => $fields['signerIds'],
				'RECIPIENT_IDS' => $fields['recipientIds'],
				'STATUS' => $fields['status'],
				'SIGNING_STATE' => $fields['signingState'],
				'HAND_OUT_STATE' => $fields['handOutState'],
				'CREATED_AT' => new DateTime(),
			]);
			if ($isPostgreSql)
			{
				$connection->commitTransaction();
			}

			return $result;
		}
		catch (\Throwable $exception)
		{
			if ($isPostgreSql)
			{
				try
				{
					$connection->rollbackTransaction();
				}
				catch (TransactionException)
				{
				}
			}

			throw $exception;
		}
	}

	public function findById(int $operationId): ?array
	{
		if ($operationId < 1)
		{
			return null;
		}

		$row = WizardOperationTable::query()
			->setSelect(['*'])
			->where('ID', $operationId)
			->fetch()
		;

		return $row ? $this->extractFromRow($row, $this->listDocuments([$operationId])[$operationId] ?? []) : null;
	}

	public function findByAuthorAndRequestId(int $authorId, string $requestId): ?array
	{
		if ($authorId < 1 || $requestId === '')
		{
			return null;
		}

		$row = WizardOperationTable::query()
			->setSelect(['*'])
			->where('CREATED_BY', $authorId)
			->where('REQUEST_ID', $requestId)
			->fetch()
		;
		if (!$row)
		{
			return null;
		}

		$operationId = (int)$row['ID'];

		return $this->extractFromRow($row, $this->listDocuments([$operationId])[$operationId] ?? []);
	}

	/**
	 * @param list<int> $documentIds
	 */
	public function findByDocuments(int $authorId, array $documentIds): ?array
	{
		$documentIds = $this->normalizeIds($documentIds);
		if ($authorId < 1 || $documentIds === [])
		{
			return null;
		}

		$links = WizardOperationDocumentTable::query()
			->setSelect(['WIZARD_OPERATION_ID', 'DOCUMENT_ID'])
			->whereIn('DOCUMENT_ID', $documentIds)
			->fetchAll()
		;
		if (count($links) !== count($documentIds))
		{
			return null;
		}

		$operationIds = array_values(array_unique(array_map(
			static fn(array $row): int => (int)$row['WIZARD_OPERATION_ID'],
			$links,
		)));
		if (count($operationIds) !== 1)
		{
			return null;
		}

		$row = WizardOperationTable::query()
			->setSelect(['*'])
			->where('ID', $operationIds[0])
			->where('CREATED_BY', $authorId)
			->fetch()
		;
		if (!$row)
		{
			return null;
		}
		$documents = $this->listDocuments($operationIds)[$operationIds[0]] ?? [];
		$storedDocumentIds = $this->normalizeIds(array_column($documents, 'documentId'));
		if ($storedDocumentIds !== $documentIds)
		{
			return null;
		}

		return $this->extractFromRow($row, $documents);
	}

	/**
	 * Claims queued or abandoned operations without owning the caller's transaction.
	 *
	 * @param list<int> $excludedOperationIds
	 * @return list<array<string, mixed>>
	 */
	public function claimQueued(int $limit, int $leaseSeconds, array $excludedOperationIds = []): array
	{
		if ($limit < 1 || $leaseSeconds < 1)
		{
			return [];
		}

		$now = new DateTime();
		$expiredAt = $now->withAddSeconds(-$leaseSeconds);
		$excludedOperationIds = $this->normalizeIds($excludedOperationIds);
		$claimedIds = [];
		$lastScannedId = 0;
		$deadline = microtime(true) + self::CLAIM_SCAN_TIME_BUDGET_SECONDS;
		do
		{
			$query = WizardOperationTable::query()
				->setSelect([
					'ID',
					'SIGNING_STATE',
					'HAND_OUT_STATE',
					'HAND_OUT_ID',
					'HAND_OUT_NEXT_ATTEMPT_AT',
				])
				->where('STATUS', 'queued')
				->where('ID', '>', $lastScannedId)
				->where($this->getAutomaticClaimFilter($now))
				->where(Query::filter()->logic('or')->whereNull('CLAIMED_AT')->where('CLAIMED_AT', '<', $expiredAt))
				->addOrder('ID')
				->setLimit(self::CLAIM_SCAN_PAGE_SIZE)
			;
			if ($excludedOperationIds !== [])
			{
				$query->whereNotIn('ID', $excludedOperationIds);
			}
			$candidates = $query->fetchAll();
			$candidateIds = array_map(
				static fn(array $candidate): int => (int)$candidate['ID'],
				$candidates,
			);
			$documents = $this->listDocuments($candidateIds);
			foreach ($candidates as $candidate)
			{
				$operationId = (int)$candidate['ID'];
				$lastScannedId = $operationId;
				if (!$this->isReadyForAutomaticClaim($candidate, $documents[$operationId] ?? [], $now))
				{
					continue;
				}
				$claimToken = Main\Security\Random::getString(64, true);
				if ($this->claim($operationId, $expiredAt, $now, $claimToken))
				{
					$claimedIds[] = $operationId;
					if (count($claimedIds) >= $limit)
					{
						break 2;
					}
				}
			}
		}
		while (count($candidates) >= self::CLAIM_SCAN_PAGE_SIZE && microtime(true) < $deadline);
		if ($claimedIds === [])
		{
			return [];
		}

		$rows = WizardOperationTable::query()
			->setSelect(['*'])
			->whereIn('ID', $claimedIds)
			->addOrder('ID')
			->fetchAll()
		;
		$documents = $this->listDocuments($claimedIds);

		return array_map(
			fn(array $row): array => $this->extractFromRow($row, $documents[(int)$row['ID']] ?? []),
			$rows,
		);
	}

	public function claimById(int $operationId, int $leaseSeconds): ?array
	{
		if ($operationId < 1 || $leaseSeconds < 1)
		{
			return null;
		}

		$now = new DateTime();
		$claimToken = Main\Security\Random::getString(64, true);
		if (!$this->claim($operationId, $now->withAddSeconds(-$leaseSeconds), $now, $claimToken))
		{
			return null;
		}

		$operation = $this->findById($operationId);

		return ($operation['claimToken'] ?? null) === $claimToken ? $operation : null;
	}

	public function renewClaim(int $operationId, string $claimToken): Main\Result
	{
		if ($operationId < 1 || $claimToken === '')
		{
			return $this->leaseStaleResult();
		}

		$entity = WizardOperationTable::getEntity();
		$connection = $entity->getConnection();
		$sqlHelper = $connection->getSqlHelper();
		$table = $sqlHelper->quote(WizardOperationTable::getTableName());
		$idColumn = $sqlHelper->quote('ID');
		$tokenColumn = $sqlHelper->quote('CLAIM_TOKEN');
		$connection->startTransaction();
		try
		{
			$row = $connection->query(
				"SELECT {$tokenColumn} FROM {$table} WHERE {$idColumn} = {$operationId} FOR UPDATE",
			)->fetch();
			if (!$row || !hash_equals((string)($row['CLAIM_TOKEN'] ?? ''), $claimToken))
			{
				$connection->commitTransaction();

				return $this->leaseStaleResult();
			}
			[$update] = $sqlHelper->prepareUpdate(WizardOperationTable::getTableName(), ['CLAIMED_AT' => new DateTime()]);
			$connection->queryExecute("UPDATE {$table} SET {$update} WHERE {$idColumn} = {$operationId}");
			$connection->commitTransaction();
		}
		catch (\Throwable $exception)
		{
			$this->rollback($connection);

			throw $exception;
		}
		WizardOperationTable::cleanCache();

		return new Main\Result();
	}

	public function saveDocumentSigningState(
		int $operationId,
		int $documentId,
		string $state,
		string $claimToken,
		?string $error = null,
		?int $attemptCount = null,
		?DateTime $nextAttemptAt = null,
	): Main\Result
	{
		if ($operationId < 1 || $documentId < 1 || $claimToken === '' || $state === '' || strlen($state) > 20)
		{
			return (new Main\Result())->addError(new Main\Error('Invalid wizard document state'));
		}
		$error = $error === null ? null : mb_strcut($error, 0, 255, 'UTF-8');
		$connection = WizardOperationTable::getEntity()->getConnection();
		$sqlHelper = $connection->getSqlHelper();
		$operationTable = $sqlHelper->quote(WizardOperationTable::getTableName());
		$documentTable = $sqlHelper->quote(WizardOperationDocumentTable::getTableName());
		$connection->startTransaction();
		try
		{
			$operation = $connection->query(
				'SELECT ' . $sqlHelper->quote('CLAIM_TOKEN') . " FROM {$operationTable}"
				. ' WHERE ' . $sqlHelper->quote('ID') . " = {$operationId} FOR UPDATE",
			)->fetch();
			if (!$operation || !hash_equals((string)($operation['CLAIM_TOKEN'] ?? ''), $claimToken))
			{
				$connection->commitTransaction();

				return $this->leaseStaleResult();
			}
			$row = $connection->query(
				'SELECT ' . $sqlHelper->quote('ID') . ', ' . $sqlHelper->quote('SIGNING_STATE')
				. " FROM {$documentTable} WHERE " . $sqlHelper->quote('WIZARD_OPERATION_ID') . " = {$operationId}"
				. ' AND ' . $sqlHelper->quote('DOCUMENT_ID') . " = {$documentId} FOR UPDATE",
			)->fetch();
			if (!$row)
			{
				$connection->commitTransaction();

				return (new Main\Result())->addError(new Main\Error('Wizard operation document not found'));
			}
			if (in_array((string)$row['SIGNING_STATE'], ['done', 'error'], true))
			{
				$connection->commitTransaction();

				return (new Main\Result())->addError(new Main\Error(
					'Wizard operation document is terminal',
					self::ERROR_DOCUMENT_TERMINAL,
				));
			}
			$fields = [
				'SIGNING_STATE' => $state,
				'SIGNING_ERROR' => $error,
				'NEXT_ATTEMPT_AT' => $nextAttemptAt,
			];
			if ($attemptCount !== null)
			{
				$fields['ATTEMPT_COUNT'] = max(0, $attemptCount);
			}
			[$update] = $sqlHelper->prepareUpdate(WizardOperationDocumentTable::getTableName(), $fields);
			$connection->queryExecute(
				"UPDATE {$documentTable} SET {$update} WHERE " . $sqlHelper->quote('ID') . ' = ' . (int)$row['ID'],
			);
			$connection->commitTransaction();
		}
		catch (\Throwable $exception)
		{
			$this->rollback($connection);

			throw $exception;
		}
		WizardOperationDocumentTable::cleanCache();

		return new Main\Result();
	}

	public function saveHandOutRetry(
		int $operationId,
		string $claimToken,
		int $attemptCount,
		string $error,
		?DateTime $nextAttemptAt,
	): Main\Result
	{
		if ($operationId < 1 || $claimToken === '')
		{
			return $this->leaseStaleResult();
		}
		$connection = WizardOperationTable::getEntity()->getConnection();
		$sqlHelper = $connection->getSqlHelper();
		$table = $sqlHelper->quote(WizardOperationTable::getTableName());
		$idColumn = $sqlHelper->quote('ID');
		$connection->startTransaction();
		try
		{
			$row = $connection->query(
				'SELECT ' . $sqlHelper->quote('CLAIM_TOKEN') . ', ' . $sqlHelper->quote('HAND_OUT_STATE')
				. " FROM {$table} WHERE {$idColumn} = {$operationId} FOR UPDATE",
			)->fetch();
			if (!$row || !hash_equals((string)($row['CLAIM_TOKEN'] ?? ''), $claimToken))
			{
				$connection->commitTransaction();

				return $this->leaseStaleResult();
			}
			if (in_array((string)$row['HAND_OUT_STATE'], ['done', 'error', 'skipped'], true))
			{
				$connection->commitTransaction();

				return (new Main\Result())->addError(new Main\Error(
					'Wizard operation branch is terminal',
					self::ERROR_BRANCH_TERMINAL,
				));
			}
			[$update] = $sqlHelper->prepareUpdate(WizardOperationTable::getTableName(), [
				'HAND_OUT_STATE' => 'running',
				'HAND_OUT_ERROR' => mb_strcut($error, 0, 255, 'UTF-8'),
				'HAND_OUT_ATTEMPT_COUNT' => max(0, $attemptCount),
				'HAND_OUT_NEXT_ATTEMPT_AT' => $nextAttemptAt,
			]);
			$connection->queryExecute("UPDATE {$table} SET {$update} WHERE {$idColumn} = {$operationId}");
			$connection->commitTransaction();
		}
		catch (\Throwable $exception)
		{
			$this->rollback($connection);

			throw $exception;
		}
		WizardOperationTable::cleanCache();

		return new Main\Result();
	}

	public function saveBranch(
		int $operationId,
		string $branch,
		string $state,
		?string $error = null,
		?int $handOutId = null,
		?string $claimToken = null,
	): Main\Result
	{
		if ($operationId < 1 || !in_array($branch, [self::BRANCH_SIGNING, self::BRANCH_HAND_OUT], true))
		{
			return (new Main\Result())->addError(new Main\Error('Invalid wizard operation branch'));
		}
		if ($state === '' || strlen($state) > 20 || ($error !== null && mb_strlen($error) > 255))
		{
			return (new Main\Result())->addError(new Main\Error('Invalid wizard operation branch state'));
		}

		$fields = $branch === self::BRANCH_SIGNING
			? ['SIGNING_STATE' => $state, 'SIGNING_ERROR' => $error]
			: [
				'HAND_OUT_STATE' => $state,
				'HAND_OUT_ERROR' => $error,
				'HAND_OUT_NEXT_ATTEMPT_AT' => null,
			];
		if ($branch === self::BRANCH_HAND_OUT && $handOutId !== null)
		{
			$fields['HAND_OUT_ID'] = $handOutId;
		}

		$entity = WizardOperationTable::getEntity();
		$connection = $entity->getConnection();
		$sqlHelper = $connection->getSqlHelper();
		$table = $sqlHelper->quote(WizardOperationTable::getTableName());
		$stateColumn = $sqlHelper->quote(
			$branch === self::BRANCH_SIGNING ? 'SIGNING_STATE' : 'HAND_OUT_STATE',
		);
		$claimTokenColumn = $sqlHelper->quote('CLAIM_TOKEN');
		$idColumn = $sqlHelper->quote('ID');
		$connection->startTransaction();

		try
		{
			$current = $connection->query(
				"SELECT {$stateColumn}, {$claimTokenColumn} FROM {$table}"
				. " WHERE {$idColumn} = {$operationId} FOR UPDATE",
			)->fetch();
			if (
				$current === false
				|| ($current['CLAIM_TOKEN'] ?? null) !== $claimToken
			)
			{
				$connection->commitTransaction();

				return $this->leaseStaleResult();
			}
			if (in_array($current[$branch === self::BRANCH_SIGNING ? 'SIGNING_STATE' : 'HAND_OUT_STATE'], ['done', 'error'], true))
			{
				$connection->commitTransaction();

				return (new Main\Result())->addError(new Main\Error(
					'Wizard operation branch is terminal',
					self::ERROR_BRANCH_TERMINAL,
				));
			}

			[$update] = $sqlHelper->prepareUpdate(WizardOperationTable::getTableName(), $fields);
			$connection->queryExecute("UPDATE {$table} SET {$update} WHERE {$idColumn} = {$operationId}");
			$connection->commitTransaction();
		}
		catch (\Throwable $exception)
		{
			try
			{
				$connection->rollbackTransaction();
			}
			catch (Main\DB\TransactionException)
			{
				// Nested rollback has already returned to the savepoint before reporting unsupported nesting.
			}

			throw $exception;
		}
		WizardOperationTable::cleanCache();

		return new Main\Result();
	}

	public function completeClaim(int $operationId, string $claimToken): Main\Result
	{
		if ($operationId < 1 || $claimToken === '')
		{
			return (new Main\Result())->addError(new Main\Error('Invalid wizard operation claim'));
		}
		$entity = WizardOperationTable::getEntity();
		$connection = $entity->getConnection();
		$sqlHelper = $connection->getSqlHelper();
		$table = $sqlHelper->quote(WizardOperationTable::getTableName());
		$idColumn = $sqlHelper->quote('ID');
		$connection->startTransaction();
		try
		{
			$row = $connection->query(
				'SELECT '
				. $sqlHelper->quote('SIGNING_STATE') . ', '
				. $sqlHelper->quote('HAND_OUT_STATE') . ', '
				. $sqlHelper->quote('CLAIM_TOKEN')
				. " FROM {$table} WHERE {$idColumn} = {$operationId} FOR UPDATE",
			)->fetch();
			if (!$row || !hash_equals((string)($row['CLAIM_TOKEN'] ?? ''), $claimToken))
			{
				$connection->commitTransaction();

				return $this->leaseStaleResult();
			}
			$terminal = static fn(string $state): bool => in_array($state, ['skipped', 'done', 'error'], true);
			$fields = ['CLAIMED_AT' => null, 'CLAIM_TOKEN' => null];
			if ($terminal((string)$row['SIGNING_STATE']) && $terminal((string)$row['HAND_OUT_STATE']))
			{
				$fields['STATUS'] = in_array('done', [$row['SIGNING_STATE'], $row['HAND_OUT_STATE']], true)
					? 'done'
					: 'error';
			}
			[$update] = $sqlHelper->prepareUpdate(WizardOperationTable::getTableName(), $fields);
			$connection->queryExecute("UPDATE {$table} SET {$update} WHERE {$idColumn} = {$operationId}");
			$connection->commitTransaction();
		}
		catch (\Throwable $exception)
		{
			try
			{
				$connection->rollbackTransaction();
			}
			catch (Main\DB\TransactionException)
			{
			}

			throw $exception;
		}
		WizardOperationTable::cleanCache();

		return new Main\Result();
	}

	protected function claim(int $operationId, DateTime $expiredAt, DateTime $now, string $claimToken): bool
	{
		$entity = WizardOperationTable::getEntity();
		$connection = $entity->getConnection();
		$sqlHelper = $connection->getSqlHelper();
		[$update] = $sqlHelper->prepareUpdate(WizardOperationTable::getTableName(), [
			'CLAIMED_AT' => $now,
			'CLAIM_TOKEN' => $claimToken,
		]);
		$where = Query::buildFilterSql(
			$entity,
			Query::filter()
				->where('ID', $operationId)
				->where('STATUS', 'queued')
				->where(
					Query::filter()
						->logic('or')
						->whereNull('CLAIMED_AT')
						->where('CLAIMED_AT', '<', $expiredAt),
				),
		);
		$connection->queryExecute(
			'UPDATE ' . $sqlHelper->quote(WizardOperationTable::getTableName()) . " SET {$update} WHERE {$where}",
		);
		WizardOperationTable::cleanCache();

		return $connection->getAffectedRowsCount() > 0;
	}

	/**
	 * @param list<int> $operationIds
	 * @return array<int, list<array<string, mixed>>>
	 */
	private function listDocuments(array $operationIds): array
	{
		if ($operationIds === [])
		{
			return [];
		}

		$documents = [];
		$rows = WizardOperationDocumentTable::query()
			->setSelect([
				'WIZARD_OPERATION_ID',
				'DOCUMENT_ID',
				'POSITION',
				'SIGNING_STATE',
				'SIGNING_ERROR',
				'CONTEXT_HASH',
				'ATTEMPT_COUNT',
				'NEXT_ATTEMPT_AT',
			])
			->whereIn('WIZARD_OPERATION_ID', $operationIds)
			->addOrder('WIZARD_OPERATION_ID')
			->addOrder('POSITION')
			->addOrder('ID')
			->fetchAll()
		;
		foreach ($rows as $row)
		{
			$documents[(int)$row['WIZARD_OPERATION_ID']][] = [
				'documentId' => (int)$row['DOCUMENT_ID'],
				'position' => (int)$row['POSITION'],
				'signingState' => (string)$row['SIGNING_STATE'],
				'signingError' => $row['SIGNING_ERROR'] ?? null,
				'contextHash' => $row['CONTEXT_HASH'] ?? null,
				'attemptCount' => (int)($row['ATTEMPT_COUNT'] ?? 0),
				'nextAttemptAt' => DateTime::createFromMainDateTimeOrNull($row['NEXT_ATTEMPT_AT'] ?? null),
			];
		}

		return $documents;
	}

	/**
	 * @param list<array<string, mixed>> $documents
	 * @return array<string, mixed>
	 */
	private function extractFromRow(array $row, array $documents): array
	{
		return [
			'id' => (int)$row['ID'],
			'createdById' => (int)$row['CREATED_BY'],
			'requestId' => (string)$row['REQUEST_ID'],
			'payloadHash' => (string)$row['PAYLOAD_HASH'],
			'signerIds' => array_map('intval', $row['SIGNER_IDS'] ?? []),
			'recipientIds' => array_map('intval', $row['RECIPIENT_IDS'] ?? []),
			'status' => (string)$row['STATUS'],
			'signingState' => (string)$row['SIGNING_STATE'],
			'signingError' => $row['SIGNING_ERROR'] ?? null,
			'handOutState' => (string)$row['HAND_OUT_STATE'],
			'handOutError' => $row['HAND_OUT_ERROR'] ?? null,
			'handOutId' => isset($row['HAND_OUT_ID']) ? (int)$row['HAND_OUT_ID'] : null,
			'handOutAttemptCount' => (int)($row['HAND_OUT_ATTEMPT_COUNT'] ?? 0),
			'handOutNextAttemptAt' => DateTime::createFromMainDateTimeOrNull(
				$row['HAND_OUT_NEXT_ATTEMPT_AT'] ?? null,
			),
			'documentIds' => array_column($documents, 'documentId'),
			'documents' => $documents,
			'createdAt' => DateTime::createFromMainDateTime($row['CREATED_AT']),
			'claimedAt' => DateTime::createFromMainDateTimeOrNull($row['CLAIMED_AT'] ?? null),
			'claimToken' => $row['CLAIM_TOKEN'] ?? null,
		];
	}

	private function getAutomaticClaimFilter(DateTime $now): Main\ORM\Query\Filter\ConditionTree
	{
		$documents = WizardOperationDocumentTable::query()
			->setSelect(['ID'])
			->setCustomBaseTableAlias('claim_document')
			->where('WIZARD_OPERATION_ID', new Main\DB\SqlExpression('%s'))
		;
		$runnableDocuments = clone $documents;
		$runnableDocuments->where(Query::filter()
			->logic('or')
			->whereIn('SIGNING_STATE', ['pending', 'running'])
			->where(Query::filter()
				->whereIn('SIGNING_STATE', ['retry', 'unknown'])
				->where(Query::filter()
					->logic('or')
					->whereNull('NEXT_ATTEMPT_AT')
					->where('NEXT_ATTEMPT_AT', '<=', $now)
				)
			)
		);

		return Query::filter()
			->logic('or')
			->where(Query::filter()
				->whereIn('HAND_OUT_STATE', ['pending', 'running'])
				->where(Query::filter()
					->logic('or')
					->where('HAND_OUT_ID', '>', 0)
					->whereNull('HAND_OUT_NEXT_ATTEMPT_AT')
					->where('HAND_OUT_NEXT_ATTEMPT_AT', '<=', $now)
				)
			)
			->where(Query::filter()
				->whereIn('SIGNING_STATE', ['pending', 'running'])
				->where(Query::filter()
					->logic('or')
					->whereExpr("NOT EXISTS({$documents->getQuery()})", ['ID'])
					->whereExpr("EXISTS({$runnableDocuments->getQuery()})", ['ID'])
				)
			)
		;
	}

	/** @param list<array<string, mixed>> $documents */
	private function isReadyForAutomaticClaim(array $operation, array $documents, DateTime $now): bool
	{
		if (in_array($operation['HAND_OUT_STATE'], ['pending', 'running'], true))
		{
			$nextAttemptAt = DateTime::createFromMainDateTimeOrNull($operation['HAND_OUT_NEXT_ATTEMPT_AT'] ?? null);
			if (
				(int)($operation['HAND_OUT_ID'] ?? 0) > 0
				|| !($nextAttemptAt instanceof DateTime)
				|| $nextAttemptAt->getTimestamp() <= $now->getTimestamp()
			)
			{
				return true;
			}
		}
		if (!in_array($operation['SIGNING_STATE'], ['pending', 'running'], true))
		{
			return false;
		}
		if ($documents === [])
		{
			return true;
		}
		foreach ($documents as $document)
		{
			if (in_array($document['signingState'], ['pending', 'running'], true))
			{
				return true;
			}
			if (
				in_array($document['signingState'], ['retry', 'unknown'], true)
				&& (
					!($document['nextAttemptAt'] instanceof DateTime)
					|| $document['nextAttemptAt']->getTimestamp() <= $now->getTimestamp()
				)
			)
			{
				return true;
			}
		}

		return false;
	}

	private function leaseStaleResult(): Main\Result
	{
		return (new Main\Result())->addError(new Main\Error(
			'Wizard operation lease is stale',
			self::ERROR_LEASE_STALE,
		));
	}

	private function rollback(Main\DB\Connection $connection): void
	{
		try
		{
			$connection->rollbackTransaction();
		}
		catch (TransactionException)
		{
		}
	}

	/**
	 * @param int[] $ids
	 * @return list<int>
	 */
	private function normalizeIds(array $ids): array
	{
		$ids = array_values(array_unique(array_filter(
			array_map('intval', $ids),
			static fn(int $id): bool => $id > 0,
		)));
		sort($ids, SORT_NUMERIC);

		return $ids;
	}
}
