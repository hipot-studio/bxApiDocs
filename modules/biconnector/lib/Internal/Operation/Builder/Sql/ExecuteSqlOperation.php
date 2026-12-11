<?php

namespace Bitrix\BIConnector\Internal\Operation\Builder\Sql;

use Bitrix\BIConnector\Access\AccessController;
use Bitrix\BIConnector\Access\ActionDictionary;
use Bitrix\BIConnector\Integration\Superset\Integrator\Dto\SqlExecutionContext;
use Bitrix\BIConnector\Integration\Superset\Integrator\Dto\User;
use Bitrix\BIConnector\Integration\Superset\Integrator\Request\IntegratorResponse;
use Bitrix\BIConnector\Internal\Feature\SqlLabRestGate;
use Bitrix\BIConnector\Internal\Feature\SupersetPlacementResolver;
use Bitrix\BIConnector\Internal\Operation\Builder\Actor;
use Bitrix\BIConnector\Internal\Operation\Builder\FailureCode;
use Bitrix\BIConnector\Internal\Operation\Builder\Refusal;
use Bitrix\BIConnector\Internal\Operation\Builder\SupersetIdentity;
use Bitrix\BIConnector\Internal\Services\SqlLab\SqlLabClock;
use Bitrix\BIConnector\Internal\Services\SqlLab\SqlLabExecutionService;
use Bitrix\BIConnector\Internal\Services\SqlLab\SqlLabRestLease;
use Bitrix\BIConnector\Internal\Services\Builder\BuilderLockManager;
use Bitrix\BIConnector\Internal\Services\SqlLab\SqlLabRestLimiter;
use Bitrix\BIConnector\Rest\SqlLabErrorMapper;
use Bitrix\BIConnector\Superset\Logger\SqlLabRestLogger;
use Bitrix\Main\Error;
use Bitrix\Main\Result;

/**
 * A read-only SQL query of a REST caller through SQL Lab, with the checks of biconnector.sqllab.execute and of
 * execute_sql together: the SqlLabRest switch, the right to edit reports, the Superset account of an active user,
 * the caller key, the shared limiter and journal of SQL Lab, the size of the query. Each check is not softer than
 * either of them.
 *
 * Success data: `columns`, `rows`, `rowCount`, `limit`, `truncated`. A refusal carries in its data only
 * `argumentPath`, `reason` and `limiterDimension`; neither the answer of the integrator nor a text of Superset other
 * than a safe `queryError` leaves the operation.
 */
final class ExecuteSqlOperation
{
	public const DEFAULT_LIMIT = 1000;
	public const MAX_LIMIT = 10000;
	public const MAX_SQL_LENGTH = 50000;

	public const BLANK_SQL_MESSAGE = 'sql is required: provide the SQL SELECT query to execute.';
	public const LONG_SQL_MESSAGE = 'sql is too long: the query must be at most 50000 characters. '
		. 'Simplify the query or split it into smaller ones.'
	;
	public const LIMIT_MESSAGE = 'limit must be an integer from 1 to 10000.';
	public const NO_EDIT_RIGHT_MESSAGE
		= 'Access denied: report editing permission (ACTION_BIC_DASHBOARD_EDIT) is required to run raw SQL.'
	;
	public const RATE_LIMIT_MESSAGE = 'Too many SQL queries. Try again later.';

	private const ACCESS_DENIED_MESSAGE = 'Access denied.';
	private const LOG_STAGE = 'execute_sql_rest';

	private readonly SqlLabRestGate $gate;
	private readonly SqlLabRestLimiter $limiter;
	private readonly ?BuilderLockManager $ownLocks;
	private readonly SqlLabExecutionService $service;
	private readonly SqlLabRestLogger $logger;
	/** @var \Closure(int): AccessController */
	private readonly \Closure $accessControllerFactory;
	private readonly SupersetIdentity $identity;
	private readonly SupersetPlacementResolver $placementResolver;
	private readonly SqlLabClock $clock;

	/**
	 * @param (\Closure(int): AccessController)|null $accessControllerFactory
	 */
	public function __construct(
		?SqlLabRestGate $gate = null,
		?SqlLabRestLimiter $limiter = null,
		?SqlLabExecutionService $service = null,
		?SqlLabRestLogger $logger = null,
		?\Closure $accessControllerFactory = null,
		?SupersetIdentity $identity = null,
		?SupersetPlacementResolver $placementResolver = null,
		?SqlLabClock $clock = null,
	)
	{
		$this->gate = $gate ?? new SqlLabRestGate();
		// Its own manager is closed right after the query instead of at the end of the hit.
		$this->ownLocks = $limiter === null ? new BuilderLockManager(SqlLabRestLimiter::LOCK_SESSIONS) : null;
		$this->limiter = $limiter ?? new SqlLabRestLimiter($this->ownLocks);
		$this->service = $service ?? new SqlLabExecutionService();
		$this->logger = $logger ?? new SqlLabRestLogger();
		$this->accessControllerFactory = $accessControllerFactory
			?? static fn(int $userId): AccessController => new AccessController($userId);
		$this->identity = $identity ?? new SupersetIdentity();
		$this->placementResolver = $placementResolver ?? new SupersetPlacementResolver();
		$this->clock = $clock ?? new SqlLabClock();
	}

	/**
	 * Runs the query as the actor.
	 *
	 * @param string $sql The query as the caller sent it.
	 * @param int $limit Rows to return, from 1 to MAX_LIMIT.
	 * @param Actor $actor The authenticated caller.
	 * @param string $callerKey The key of the webhook or the application the caller came with.
	 * @return Result
	 */
	public function execute(string $sql, int $limit, Actor $actor, string $callerKey): Result
	{
		try
		{
			$admitted = $this->admit($actor, $callerKey);
		}
		catch (\Throwable)
		{
			// As biconnector.sqllab.execute: any failure is unavailability, and nothing before the limiter is journaled
			return $this->unavailable('sql_unavailable');
		}
		if (!$admitted->isSuccess())
		{
			return $admitted;
		}

		$user = $admitted->getData()['user'];
		$startedAt = $this->clock->microtime();
		$event = [
			'placement' => $this->resolvePlacement(),
			'outcome' => 'error',
			'rowCount' => 0,
			'limit' => $limit >= 1 && $limit <= self::MAX_LIMIT ? $limit : 0,
			'limiterDimension' => null,
			'code' => 'SQLLAB_UNAVAILABLE',
			'source' => null,
			'correlationId' => null,
			'userId' => $actor->userId,
			'callerKey' => $callerKey,
		];

		try
		{
			$result = $this->runLimited($sql, $limit, $user, $actor, $event);
		}
		catch (\Throwable)
		{
			$result = $this->unavailable('sql_unavailable');
			$event['code'] = 'SQLLAB_UNAVAILABLE';
			$event['outcome'] = 'error';
		}
		finally
		{
			$event['durationMs'] = max(0, (int)round(($this->clock->microtime() - $startedAt) * 1000));
			try
			{
				$this->logger->log($event);
			}
			catch (\Throwable)
			{
			}
		}

		return $result;
	}

	/**
	 * The checks before the limiter of SQL Lab: a call refused here is covered by no quota of SQL Lab, so it is
	 * not journaled, as biconnector.sqllab.execute does not journal it.
	 */
	private function admit(Actor $actor, string $callerKey): Result
	{
		try
		{
			$isEnabled = $this->gate->isEnabled($actor->userId);
		}
		catch (\Throwable)
		{
			$isEnabled = false;
		}
		if (!$isEnabled)
		{
			return Refusal::error(FailureCode::AccessDenied, self::ACCESS_DENIED_MESSAGE);
		}

		$accessController = ($this->accessControllerFactory)($actor->userId);
		if (!$accessController->check(ActionDictionary::ACTION_BIC_DASHBOARD_EDIT))
		{
			return Refusal::error(FailureCode::AccessDenied, self::NO_EDIT_RIGHT_MESSAGE);
		}

		$identity = $this->identity->forWrite($actor->userId);
		if (!$identity->isSuccess())
		{
			return $identity;
		}

		$user = $identity->getData()['user'] ?? null;
		if (!$user instanceof User || !$user->active)
		{
			return Refusal::error(FailureCode::AccessDenied, self::ACCESS_DENIED_MESSAGE);
		}

		if (trim($callerKey) === '')
		{
			return Refusal::error(FailureCode::AccessDenied, self::ACCESS_DENIED_MESSAGE);
		}

		return (new Result())->setData(['user' => $user]);
	}

	private function runLimited(string $sql, int $limit, User $user, Actor $actor, array &$event): Result
	{
		$acquired = $this->limiter->acquire($actor->userId, $event['callerKey']);
		if (!$acquired->isSuccess())
		{
			$this->ownLocks?->close();
			$dimension = $acquired->getData()['limiterDimension'] ?? null;
			$event['limiterDimension'] = $dimension;

			return $this->refuse($acquired->getErrors(), null, $event, $dimension);
		}

		$lease = $acquired->getData()['lease'] ?? null;
		if (!$lease instanceof SqlLabRestLease)
		{
			$this->ownLocks?->close();

			return $this->unavailable('sql_unavailable');
		}

		try
		{
			$invalid = $this->findInvalidArgument($sql, $limit);
			if ($invalid !== null)
			{
				$event['code'] = 'SQLLAB_INVALID_QUERY';
				$event['outcome'] = 'invalid';

				return $invalid;
			}

			$executed = $this->service->execute($sql, $limit, SqlExecutionContext::forRest($user));
		}
		finally
		{
			$lease->release();
			$this->ownLocks?->close();
		}

		if (!$executed->isSuccess())
		{
			$response = $executed->getData()['integratorResponse'] ?? null;

			return $this->refuse(
				$executed->getErrors(),
				$response instanceof IntegratorResponse ? $response : null,
				$event,
				null,
				['stage' => self::LOG_STAGE, 'user_id' => $actor->userId],
			);
		}

		$data = $executed->getData();
		$event['outcome'] = 'success';
		$event['code'] = 'SQLLAB_OK';
		$event['rowCount'] = $data['rowCount'];
		$event['limit'] = $data['limit'];

		return (new Result())->setData([
			'columns' => $data['columns'],
			'rows' => $data['rows'],
			'rowCount' => $data['rowCount'],
			'limit' => $data['limit'],
			'truncated' => $data['truncated'],
		]);
	}

	private function findInvalidArgument(string $sql, int $limit): ?Result
	{
		if (trim($sql) === '')
		{
			return Refusal::error(FailureCode::InvalidArgument, self::BLANK_SQL_MESSAGE)
				->setData(['argumentPath' => 'sql'])
			;
		}
		if (mb_strlen($sql) > self::MAX_SQL_LENGTH)
		{
			return Refusal::error(FailureCode::InvalidArgument, self::LONG_SQL_MESSAGE)
				->setData(['argumentPath' => 'sql'])
			;
		}
		if ($limit < 1 || $limit > self::MAX_LIMIT)
		{
			return Refusal::error(FailureCode::InvalidArgument, self::LIMIT_MESSAGE)
				->setData(['argumentPath' => 'limit'])
			;
		}

		return null;
	}

	/**
	 * A refusal of SQL Lab in the terms of the builder operations. The journal keeps the code of SQL Lab, as the
	 * journal of biconnector.sqllab.execute does.
	 *
	 * @param Error[] $errors
	 */
	private function refuse(
		array $errors,
		?IntegratorResponse $response,
		array &$event,
		?string $limiterDimension,
		array $logContext = [],
	): Result
	{
		$code = self::sqlLabCode($errors);
		$event['code'] = $code;
		$event['outcome'] = match ($code) {
			'SQLLAB_INVALID_QUERY' => 'invalid',
			'SQLLAB_ACCESS_DENIED' => 'denied',
			'SQLLAB_RATE_LIMIT_EXCEEDED' => 'rate_limited',
			'SQLLAB_TIMEOUT_ERROR' => 'timeout',
			default => 'error',
		};

		// A query Superset could not run as the actor is not a query to fix: its reason is read from the very
		// response SQL Lab received, since the shared codes of SQL Lab do not carry it.
		$actAsRefusal = $response === null ? null : Refusal::actAsFailure($response->getErrors(), $logContext);
		if ($actAsRefusal !== null)
		{
			return Refusal::withSourceError($actAsRefusal, $response->getSourceError());
		}

		$result = match ($code) {
			'SQLLAB_INVALID_QUERY' => Refusal::error(
				FailureCode::InvalidArgument,
				(new SqlLabErrorMapper())->mapErrors($errors)['error_description'],
			)->setData(['argumentPath' => 'sql']),
			'SQLLAB_ACCESS_DENIED' => Refusal::error(FailureCode::AccessDenied, self::ACCESS_DENIED_MESSAGE),
			'SQLLAB_RATE_LIMIT_EXCEEDED' => Refusal::error(FailureCode::RateLimit, self::RATE_LIMIT_MESSAGE)
				->setData($limiterDimension === null ? [] : ['limiterDimension' => $limiterDimension]),
			'SQLLAB_TIMEOUT_ERROR' => $this->unavailable('sql_timeout'),
			default => $this->unavailable('sql_unavailable'),
		};

		return Refusal::withSourceError($result, $response?->getSourceError());
	}

	private function unavailable(string $reason): Result
	{
		return Refusal::error(FailureCode::Unavailable, Refusal::UNAVAILABLE_BI_MESSAGE)
			->setData(['reason' => $reason])
		;
	}

	/**
	 * @param Error[] $errors
	 */
	private static function sqlLabCode(array $errors): string
	{
		$known = [
			'SQLLAB_INVALID_QUERY',
			'SQLLAB_ACCESS_DENIED',
			'SQLLAB_RATE_LIMIT_EXCEEDED',
			'SQLLAB_TIMEOUT_ERROR',
			'SQLLAB_UNAVAILABLE',
		];
		foreach ($errors as $error)
		{
			if ($error instanceof Error && in_array($error->getCode(), $known, true))
			{
				return $error->getCode();
			}
		}

		return 'SQLLAB_UNAVAILABLE';
	}

	private function resolvePlacement(): string
	{
		try
		{
			return $this->placementResolver->resolve();
		}
		catch (\Throwable)
		{
			return '';
		}
	}
}
