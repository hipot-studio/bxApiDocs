<?php

namespace Bitrix\BIConnector\DataSourceConnector\Rls;

use Bitrix\BIConnector\Access\Rls\RlsFingerprint;
use Bitrix\BIConnector\Access\Rls\RlsLinkCondition;
use Bitrix\BIConnector\DataSourceConnector\Connector\Base;
use Bitrix\BIConnector\DataSourceConnector\Connector\Sql;
use Bitrix\BIConnector\Internal\Services\TableLink\TableLinkValidator;
use Bitrix\BIConnector\Manager;
use Bitrix\BIConnector\Services\ApacheSuperset;

/**
 * The keys of the parent rows of a link, read on the database of the portal, for a child table outside it.
 *
 * The main query and the aggregate of one request are separate readings of the child, so the keys are remembered
 * for the process; a refusal is remembered as well. Nothing is kept between requests: the rows of the parent change
 * without the fingerprint of the rules changing.
 */
class RlsLinkKeyReader
{
	public const MAX_KEYS = TableLinkValidator::EXTERNAL_KEY_LIMIT;

	/** @var array<string, list<string>|RlsApplyException> */
	private static array $memo = [];

	private ?int $sqlTimeLimitSeconds = null;

	/** @var callable|null */
	private $abortCheck = null;

	/**
	 * @param (\Closure(string): ?Base)|null $parentConnector Connector of a parent table by its code;
	 * createParentConnector() by default.
	 */
	public function __construct(private readonly ?\Closure $parentConnector = null)
	{
	}

	/**
	 * The connector of the parent table of a link, null when there is none.
	 *
	 * The service is built directly: Manager::createService() would switch the service of the current request.
	 */
	public static function createParentConnector(string $tableCode): ?Base
	{
		return (new ApacheSuperset(Manager::getInstance()))->getDataSourceConnector($tableCode);
	}

	/**
	 * Bounds the query of the keys as the query of the child table is bounded: by the time limit of the load
	 * protection and by the check that the client is gone. A bound left null keeps the one of the parent connector.
	 */
	public function setQueryLimits(?int $sqlTimeLimitSeconds, ?callable $abortCheck): void
	{
		$this->sqlTimeLimitSeconds = $sqlTimeLimitSeconds;
		$this->abortCheck = $abortCheck;
	}

	/**
	 * Forgets the remembered keys, for a process that serves more than one request.
	 */
	public static function reset(): void
	{
		self::$memo = [];
	}

	/**
	 * @return list<string> Distinct keys of the parent rows that pass the condition of the parent; an empty list
	 * when no row passes.
	 *
	 * @throws RlsApplyException
	 */
	public function read(RlsLinkCondition $link): array
	{
		$memoKey = implode("\n", [
			$link->parentTableCode,
			$link->parentFieldCode,
			RlsFingerprint::buildCanon($link->parent),
		]);

		if (!array_key_exists($memoKey, self::$memo))
		{
			try
			{
				self::$memo[$memoKey] = $this->select($link);
			}
			catch (RlsApplyException $exception)
			{
				self::$memo[$memoKey] = $exception;
			}
			catch (\Throwable)
			{
				self::$memo[$memoKey] = new RlsApplyException(RlsScope::REASON_COMPILE_FAILED);
			}
		}

		$keys = self::$memo[$memoKey];
		if ($keys instanceof RlsApplyException)
		{
			throw $keys;
		}

		return $keys;
	}

	/**
	 * @return list<string>
	 *
	 * @throws RlsApplyException
	 */
	private function select(RlsLinkCondition $link): array
	{
		$parent = $this->parentConnector !== null
			? ($this->parentConnector)($link->parentTableCode)
			: static::createParentConnector($link->parentTableCode)
		;

		if (!$parent instanceof Sql)
		{
			throw new RlsApplyException(RlsScope::REASON_CONNECTOR_UNSUPPORTED);
		}

		if ($this->sqlTimeLimitSeconds !== null)
		{
			$parent->setSqlTimeLimitSeconds($this->sqlTimeLimitSeconds);
		}

		if ($this->abortCheck !== null)
		{
			$parent->setAbortCheck($this->abortCheck);
		}

		$keys = $parent->selectRlsKeys($link->parent, $link->parentFieldCode, static::MAX_KEYS + 1);
		if (count($keys) > static::MAX_KEYS)
		{
			throw new RlsApplyException(RlsScope::REASON_LINK_TOO_WIDE);
		}

		return $keys;
	}
}
