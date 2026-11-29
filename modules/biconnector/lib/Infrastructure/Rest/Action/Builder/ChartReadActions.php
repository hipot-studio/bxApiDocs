<?php

namespace Bitrix\BIConnector\Infrastructure\Rest\Action\Builder;

use Bitrix\BIConnector\Infrastructure\Rest\Attribute\FailureCodes;
use Bitrix\BIConnector\Infrastructure\Rest\Attribute\Quota;
use Bitrix\BIConnector\Infrastructure\Rest\Request\Builder\Chart\GetChartRequest;
use Bitrix\BIConnector\Infrastructure\Rest\Request\Builder\Chart\ListChartsRequest;
use Bitrix\BIConnector\Integration\Superset\Model\SupersetDashboardTable;
use Bitrix\BIConnector\Internal\Operation\Builder\Chart\GetChartOperation;
use Bitrix\BIConnector\Internal\Operation\Builder\Chart\ListChartsOperation;
use Bitrix\BIConnector\Internal\Operation\Builder\FailureCode;
use Bitrix\BIConnector\Internal\Services\Builder\BuilderQuotaClass;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Rest\V3\Interaction\Response\ArrayResponse;

/**
 * biconnector.builder.chart.list and .get: the answers of list_charts and get_chart.
 *
 * Like the tools, both check access to BI only and do not narrow charts to the dashboards the caller may
 * view (the known gap of PRD §4.2, closed by S2/S3).
 */
trait ChartReadActions
{
	use BuilderOperationSupport;

	/**
	 * Charts of the portal, up to 50 a page, with `total`, `limit`, `offset` and `has_more`.
	 */
	#[Quota(BuilderQuotaClass::Read)]
	#[FailureCodes(
		FailureCode::AccessDenied,
		FailureCode::FeatureDisabled,
		FailureCode::Unavailable,
		FailureCode::InvalidArgument,
		FailureCode::RateLimit,
	)]
	public function listAction(ListChartsRequest $request): ArrayResponse
	{
		$actor = $this->createAvailableActor();

		$result = ServiceLocator::getInstance()->get(ListChartsOperation::class)->execute(
			$request->limit,
			$request->offset,
			$actor,
		);

		return new ArrayResponse($this->answer($result));
	}

	/**
	 * Configuration of a chart: name, visualization type, dataset, owners, consumer dashboards and the
	 * query part of `params`.
	 */
	#[Quota(BuilderQuotaClass::Read)]
	#[FailureCodes(
		FailureCode::NotFound,
		FailureCode::AccessDenied,
		FailureCode::FeatureDisabled,
		FailureCode::Unavailable,
		FailureCode::InvalidArgument,
		FailureCode::RateLimit,
	)]
	public function getAction(GetChartRequest $request): ArrayResponse
	{
		$actor = $this->createAvailableActor();

		$result = ServiceLocator::getInstance()->get(GetChartOperation::class)->execute($request->chartId, $actor);
		$answer = $this->answer($result, $request->chartId);
		if ($result->isSuccess() && is_array($answer['dashboards'] ?? null))
		{
			$answer['dashboards'] = self::portalDashboards($answer['dashboards']);
		}

		return new ArrayResponse($answer);
	}

	/**
	 * Superset gives the consumer dashboards by its own ids, while every dashboard method takes the portal id:
	 * the ids are translated, the shape of the answer stays. A Superset dashboard without a portal record
	 * is not a report of the portal and is left out.
	 *
	 * @param array<int, array{id: int, title: string}> $dashboards
	 * @return array<int, array{id: int, title: string}>
	 */
	private static function portalDashboards(array $dashboards): array
	{
		$externalIds = array_values(array_unique(array_filter(array_map(
			static fn(array $dashboard): int => (int)($dashboard['id'] ?? 0),
			$dashboards,
		))));
		if ($externalIds === [])
		{
			return [];
		}

		$portalIds = [];
		$rows = SupersetDashboardTable::query()
			->setSelect(['ID', 'EXTERNAL_ID'])
			->whereIn('EXTERNAL_ID', $externalIds)
			->exec()
		;
		while ($row = $rows->fetch())
		{
			$portalIds[(int)$row['EXTERNAL_ID']][] = (int)$row['ID'];
		}

		$result = [];
		foreach ($dashboards as $dashboard)
		{
			foreach ($portalIds[(int)($dashboard['id'] ?? 0)] ?? [] as $portalId)
			{
				$result[] = ['id' => $portalId, 'title' => (string)($dashboard['title'] ?? '')];
			}
		}

		return $result;
	}
}
