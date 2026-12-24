<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Repository;

use Bitrix\AiAssistant\Entity\McpIssuedToken;
use Bitrix\AiAssistant\Model\McpIssuedTokenTable;
use Bitrix\Main\Application;
use Bitrix\Main\DB\Connection;
use Bitrix\Main\SystemException;
use Bitrix\Main\Type\DateTime;

final class McpIssuedTokenRepository
{
	private const SCOPE_SEPARATOR = ',';
	private const LOCK_PREFIX = 'aiassistant_mcp_issued_token_';
	private const LOCK_TIMEOUT = 5;
	private const IDENTITY_LOCK_TIMEOUT = 0;
	private const EXPIRED_RETENTION = '-30 days';

	/**
	 * Columns the registry had before LAST_ACTIVITY_AT. The previous issue and the local revocation
	 * must keep working on a portal where the migration adding the column is not installed yet, so
	 * they never name it, neither on read nor on write.
	 */
	private const LEGACY_FIELDS = [
		'ID',
		'USER_ID',
		'TYPE',
		'TITLE',
		'SCOPES',
		'PUID',
		'IAT',
		'EXPIRES_AT',
		'CREATED_AT',
	];

	private readonly Connection $connection;

	public function __construct(?Connection $connection = null)
	{
		$this->connection = $connection ?? Application::getConnection();
	}

	/**
	 * A BI connection stays single: the alive record of the same user is replaced under a named lock,
	 * because no DB constraint holds the single record. A user connection is added instead, so the
	 * portal keeps several of them; until the management mode is confirmed enabled, the caller leaves
	 * $independentUserInsert off and a user record keeps being replaced the previous way.
	 *
	 * An issue never removes an expired record: it stays until the retention edge, so a closed
	 * connection is still visible for a while.
	 *
	 * @return int Id of the stored record
	 */
	public function save(McpIssuedToken $token, bool $independentUserInsert = false): int
	{
		// Before the write, so that the record being stored is never the one the edge collects.
		$this->deleteExpiredBeforeRetentionEdge($token->userId);

		return $independentUserInsert && $token->type !== McpIssuedToken::TYPE_BI
			? $this->insert($token)
			: $this->replaceAliveUnderLock($token);
	}

	public function findAlive(int $userId, string $type = McpIssuedToken::TYPE_USER): ?McpIssuedToken
	{
		$row = McpIssuedTokenTable::query()
			->setSelect(self::LEGACY_FIELDS)
			->where('USER_ID', $userId)
			->where('TYPE', $type)
			->where('EXPIRES_AT', '>', new DateTime())
			->setOrder(['ID' => 'DESC'])
			->setLimit(1)
			->fetch()
		;

		return $row ? $this->makeToken($row) : null;
	}

	public function findById(int $id): ?McpIssuedToken
	{
		$row = McpIssuedTokenTable::query()
			->setSelect(self::LEGACY_FIELDS)
			->where('ID', $id)
			->setLimit(1)
			->fetch()
		;

		return $row ? $this->makeToken($row) : null;
	}

	/**
	 * The record of the token identity the revocation service names. Reads the activity, so a portal
	 * before the migration gets an exception here instead of a row: the optional accounting skips it
	 * and a new operation refuses on it, while the previous paths above stay untouched.
	 */
	public function findByIdentity(int $puid, int $iat): ?McpIssuedToken
	{
		$row = McpIssuedTokenTable::query()
			->setSelect([...self::LEGACY_FIELDS, 'LAST_ACTIVITY_AT'])
			->where('PUID', $puid)
			->where('IAT', $iat)
			->setOrder(['ID' => 'DESC'])
			->setLimit(1)
			->fetch()
		;

		return $row ? $this->makeToken($row) : null;
	}

	/**
	 * One read of the column the migration adds: a new operation calls it to refuse before any
	 * mutation of its own, instead of asking the database for the schema on every request.
	 */
	public function assertActivityFieldExists(): void
	{
		McpIssuedTokenTable::query()
			->setSelect(['LAST_ACTIVITY_AT'])
			->setLimit(1)
			->fetch()
		;
	}

	public function updateLastActivity(int $id, DateTime $activityAt): void
	{
		$result = McpIssuedTokenTable::update($id, ['LAST_ACTIVITY_AT' => $activityAt]);
		if (!$result->isSuccess())
		{
			throw new SystemException('Unable to update MCP issued token activity');
		}
	}

	/**
	 * A connection issued before the registry existed, added on its first use. Not save(): the
	 * previous issue replaces the alive record of the same kind, and a plain bearer request must
	 * never replace or collect anything.
	 */
	public function addBackfilledRecord(McpIssuedToken $token): int
	{
		return $this->insert($token);
	}

	public function deleteById(int $id): void
	{
		McpIssuedTokenTable::delete($id);
	}

	/**
	 * @return bool False when the lock is held by a parallel request of the same token.
	 */
	public function lockIdentity(int $puid, int $iat): bool
	{
		return $this->connection->lock($this->identityLockKey($puid, $iat), self::IDENTITY_LOCK_TIMEOUT);
	}

	public function unlockIdentity(int $puid, int $iat): void
	{
		$this->connection->unlock($this->identityLockKey($puid, $iat));
	}

	/**
	 * The portal revocation service receives the same token identity fields.
	 */
	public function deleteByRevocationKey(int $puid, int $iat, int $exp): void
	{
		McpIssuedTokenTable::deleteByFilter([
			'=PUID' => $puid,
			'=IAT' => $iat,
			'=EXPIRES_AT' => DateTime::createFromTimestamp($exp),
		]);
	}

	public function deleteByUser(int $userId): void
	{
		McpIssuedTokenTable::deleteByFilter(['=USER_ID' => $userId]);
	}

	public function deleteByUserAndType(int $userId, string $type): void
	{
		McpIssuedTokenTable::deleteByFilter([
			'=USER_ID' => $userId,
			'=TYPE' => $type,
		]);
	}

	private function replaceAliveUnderLock(McpIssuedToken $token): int
	{
		$lockKey = self::LOCK_PREFIX . $token->userId . '_' . $token->type;
		if (!$this->connection->lock($lockKey, self::LOCK_TIMEOUT))
		{
			throw new SystemException('Unable to acquire MCP issued token DB lock');
		}

		try
		{
			$current = $this->findAlive($token->userId, $token->type);
			if ($current !== null && $current->iat > $token->iat)
			{
				throw new SystemException('Newer MCP issued token already stored');
			}

			$this->deleteAliveByUserAndType($token->userId, $token->type);

			return $this->insert($token);
		}
		finally
		{
			$this->connection->unlock($lockKey);
		}
	}

	private function insert(McpIssuedToken $token): int
	{
		$fields = [
			'USER_ID' => $token->userId,
			'TYPE' => $token->type,
			'TITLE' => $token->title,
			'SCOPES' => implode(self::SCOPE_SEPARATOR, $token->scopes),
			'PUID' => $token->puid,
			'IAT' => $token->iat,
			'EXPIRES_AT' => $token->expiresAt,
			'CREATED_AT' => $token->createdAt ?? new DateTime(),
		];
		if ($token->lastActivityAt !== null)
		{
			// Named only when it has a value, so the previous issue keeps the previous column set.
			$fields['LAST_ACTIVITY_AT'] = $token->lastActivityAt;
		}

		$result = McpIssuedTokenTable::add($fields);
		$id = (int)$result->getId();
		if (!$result->isSuccess() || $id <= 0)
		{
			throw new SystemException('Unable to save MCP issued token');
		}

		return $id;
	}

	private function deleteAliveByUserAndType(int $userId, string $type): void
	{
		McpIssuedTokenTable::deleteByFilter([
			'=USER_ID' => $userId,
			'=TYPE' => $type,
			'>EXPIRES_AT' => new DateTime(),
		]);
	}

	private function identityLockKey(int $puid, int $iat): string
	{
		return self::LOCK_PREFIX . 'identity_' . $puid . '_' . $iat;
	}

	private function deleteExpiredBeforeRetentionEdge(int $userId): void
	{
		McpIssuedTokenTable::deleteByFilter([
			'=USER_ID' => $userId,
			'<EXPIRES_AT' => (new DateTime())->add(self::EXPIRED_RETENTION),
		]);
	}

	private function makeToken(array $row): McpIssuedToken
	{
		$scopes = (string)$row['SCOPES'] === ''
			? []
			: explode(self::SCOPE_SEPARATOR, (string)$row['SCOPES']);

		return new McpIssuedToken(
			userId: (int)$row['USER_ID'],
			title: (string)$row['TITLE'],
			scopes: $scopes,
			puid: (int)$row['PUID'],
			iat: (int)$row['IAT'],
			expiresAt: $row['EXPIRES_AT'],
			type: (string)$row['TYPE'],
			createdAt: $row['CREATED_AT'],
			id: (int)$row['ID'],
			lastActivityAt: $row['LAST_ACTIVITY_AT'] ?? null,
		);
	}
}
