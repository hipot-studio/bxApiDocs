<?php

namespace Bitrix\BIConnector\Infrastructure\Rest\Controller\Builder;

use Bitrix\BIConnector\Infrastructure\Rest\Action\Builder\BuilderOperationSupport;
use Bitrix\BIConnector\Infrastructure\Rest\Attribute\FailureCodes;
use Bitrix\BIConnector\Infrastructure\Rest\Attribute\Quota;
use Bitrix\BIConnector\Infrastructure\Rest\Attribute\RequiresSuperset;
use Bitrix\BIConnector\Infrastructure\Rest\Controller\AbstractBuilderController;
use Bitrix\BIConnector\Infrastructure\Rest\Dto\Builder\SqlResultDto;
use Bitrix\BIConnector\Infrastructure\Rest\Request\Builder\Sql\ExecuteSqlRequest;
use Bitrix\BIConnector\Infrastructure\Rest\Support\SqlBeforeProactiveFilter;
use Bitrix\BIConnector\Internal\Operation\Builder\FailureCode;
use Bitrix\BIConnector\Internal\Operation\Builder\Sql\ExecuteSqlOperation;
use Bitrix\BIConnector\Internal\Services\Builder\BuilderQuotaClass;
use Bitrix\BIConnector\Rest\SqlLabCallContextResolver;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Rest\V3\Attribute\DtoType;
use Bitrix\Rest\V3\Interaction\Response\ArrayResponse;

/**
 * biconnector.builder.sql.execute: a read-only SQL query through SQL Lab, with the checks, the limiter and the
 * journal biconnector.sqllab.execute has, answered as execute_sql answers it.
 */
#[DtoType(SqlResultDto::class)]
final class Sql extends AbstractBuilderController
{
	use BuilderOperationSupport;
	use SqlBeforeProactiveFilter;

	/**
	 * Runs a single SELECT: `columns`, `rows`, `rowCount`, the applied `limit` and `truncated`.
	 */
	#[Quota(BuilderQuotaClass::Read)]
	#[RequiresSuperset]
	#[FailureCodes(
		FailureCode::AccessDenied,
		FailureCode::FeatureDisabled,
		FailureCode::Unavailable,
		FailureCode::InvalidArgument,
		FailureCode::RateLimit,
	)]
	public function executeAction(ExecuteSqlRequest $request): ArrayResponse
	{
		$actor = $this->createAvailableActor();

		$result = ServiceLocator::getInstance()->get(ExecuteSqlOperation::class)->execute(
			$this->getSqlBeforeProactiveFilter($request->sql),
			$request->limit,
			$actor,
			$this->getSqlLabCallerKey(),
		);

		$data = $this->requireResultData($result);
		// A row is an object keyed by column names even when they read as list indexes, e.g. `SELECT 1 AS "0"`.
		$data['rows'] = array_map(static fn(array $row): object => (object)$row, $data['rows']);

		return new ArrayResponse($data);
	}

	/**
	 * Only an OAuth application or a webhook, checked as biconnector.sqllab.execute checks it; for any other
	 * caller the key is empty and the operation refuses the call.
	 */
	private function getSqlLabCallerKey(): string
	{
		$server = $this->getServer();
		if ($server === null)
		{
			return '';
		}

		return (new SqlLabCallContextResolver())->resolveCallerKey($server) ?? '';
	}
}
