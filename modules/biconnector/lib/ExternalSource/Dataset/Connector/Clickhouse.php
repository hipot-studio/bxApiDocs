<?php

namespace Bitrix\BIConnector\ExternalSource\Dataset\Connector;

use Bitrix\BIConnector\ExternalSource\Type;

final class Clickhouse extends ExternalSql
{
	/**
	 * Budget of a query when the load protection sets none. It matches the time the connection used to wait for an
	 * answer before the budget existed, so a report that used to finish keeps finishing.
	 */
	private const UNPROTECTED_SQL_TIME_LIMIT_SECONDS = 300;

	protected function getType(): Type
	{
		return Type::Clickhouse;
	}

	/**
	 * The query runs on an external server over HTTP, so it is not queued behind the requests that load the
	 * database of the portal.
	 *
	 * A link to a parent table of the portal is the exception: the keys of the parent rows are read on the
	 * database of the portal, still outside the lock and the slots of the portal. The decision is taken before
	 * the conditions of the user are known, so it cannot depend on the link; that reading is bounded by the number
	 * of keys and by the time limit of the load protection when it is on, and such requests by the pool of slots
	 * of external tables.
	 *
	 * @return bool
	 */
	public function requiresPortalDataLock(): bool
	{
		return false;
	}

	/**
	 * Nothing outside of the load protection limits a ClickHouse query, so the server is always given a budget:
	 * the one of the load protection when it is on, a fixed one otherwise.
	 *
	 * @return int
	 */
	protected function getConnectionTimeLimitSeconds(): int
	{
		return $this->sqlTimeLimitSeconds ?? self::UNPROTECTED_SQL_TIME_LIMIT_SECONDS;
	}
}
