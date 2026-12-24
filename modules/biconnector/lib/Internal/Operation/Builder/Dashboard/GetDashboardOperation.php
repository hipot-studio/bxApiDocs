<?php

namespace Bitrix\BIConnector\Internal\Operation\Builder\Dashboard;

use Bitrix\BIConnector\Superset\Dashboard\ReportSliceLink;
use Bitrix\BIConnector\Access\Superset\CompanyStructureFullAccessPolicy;
use Bitrix\BIConnector\Configuration\Feature;
use Bitrix\BIConnector\Integration\Superset\Integrator\Dto\User;
use Bitrix\BIConnector\Integration\Superset\Integrator\ActAsFailure;
use Bitrix\BIConnector\Integration\Superset\Integrator\IntegratorFactory;
use Bitrix\BIConnector\Integration\Superset\Repository\SupersetUserRepository;
use Bitrix\BIConnector\Internal\Integration\AiAssistant\Filter\AppliedFilters;
use Bitrix\BIConnector\Internal\Integration\AiAssistant\UrlParameter\UrlParameters;
use Bitrix\BIConnector\Internal\Operation\Builder\Actor;
use Bitrix\BIConnector\Internal\Operation\Builder\FailureCode;
use Bitrix\BIConnector\Internal\Operation\Builder\Refusal;
use Bitrix\Main\Error;
use Bitrix\Main\Result;

/**
 * Skeleton of a dashboard the actor may view: its charts with their aggregates and its filters,
 * without row-level data. The arguments come resolved: pinned context is the business of an entry point.
 * The shape of `appliedFilters` is not checked here: get_dashboard_meta takes a scalar `value` and wraps it,
 * so an entry without the tool schema checks the shape itself.
 *
 * Data: the answer of get_dashboard_meta — `dashboard`, `caller_filters`, `charts`, `available_filters`,
 * and, when the overview has them, `meta` and `filter_coverage`.
 */
final class GetDashboardOperation
{
	private const CHART_FIELDS = [
		'id', 'name', 'kind', 'viz_label', 'tab_path', 'description', 'stats', 'stats_omitted', 'column_descriptions',
		'no_access', 'error',
	];

	private const FILTER_FIELDS = [
		'name', 'kind', 'column', 'default', 'passthrough', 'allowed_values',
	];

	private readonly ReadyDashboardGuard $guard;
	/** @var \Closure(int): ?User */
	private readonly \Closure $findSupersetUser;

	/**
	 * @param \Closure(int): ?User|null $findSupersetUser Superset account of a portal user; the repository by default.
	 */
	public function __construct(?ReadyDashboardGuard $guard = null, ?\Closure $findSupersetUser = null)
	{
		$this->guard = $guard ?? new ReadyDashboardGuard();
		$this->findSupersetUser = $findSupersetUser
			?? static fn(int $userId): ?User => (new SupersetUserRepository())->getById($userId)
		;
	}

	/**
	 * @param array $appliedFilters Filters as get_dashboard_meta takes them: `name` and `value` each.
	 * @param array $urlParams Values of the url parameters of a parameterized dashboard.
	 */
	public function execute(int $dashboardId, array $appliedFilters, array $urlParams, Actor $actor): Result
	{
		$userId = $actor->userId;

		$loadResult = $this->guard->forView($dashboardId, $actor);
		if (!$loadResult->isSuccess())
		{
			return $loadResult;
		}
		$dashboard = $loadResult->getData()['dashboard'];
		$externalId = (int)$dashboard->getExternalId();

		$filters = new AppliedFilters($userId);
		// The dashboard config is needed even without caller filters: a dashboard with
		// its own period default in the builder must not get the portal period on top of it.
		$dashboardDtoResp = IntegratorFactory::getInstance()->getDashboardById($externalId);
		if ($dashboardDtoResp->hasErrors() || !$dashboardDtoResp->getData())
		{
			return Refusal::integratorFailure(
				$dashboardDtoResp,
				['stage' => 'get_dashboard_meta.dashboard_metadata', 'dashboard_id' => $dashboardId, 'user_id' => $userId],
			);
		}
		$dashboardDto = $dashboardDtoResp->getData();
		if (!empty($appliedFilters))
		{
			$validateResult = $filters->validate($dashboardDto, $appliedFilters);
			if (!$validateResult->isSuccess())
			{
				return Refusal::invalidArgument($validateResult);
			}
		}
		$resolveResult = $filters->resolve($dashboard, $dashboardDto, $appliedFilters);
		if (!$resolveResult->isSuccess())
		{
			return Refusal::invalidArgument($resolveResult);
		}
		$resolvedFilters = $resolveResult->getData()['filters'];
		$supersetFilters = $filters->convertToSupersetExtraFormData($resolvedFilters);

		$urlParamsResult = (new UrlParameters($userId))->resolve($dashboardId, $urlParams);
		if (!$urlParamsResult->isSuccess())
		{
			return Refusal::invalidArgument($urlParamsResult);
		}

		// While the table permission axis is on, Superset reads on behalf of the actor, and without a Superset
		// account there is no read at all. Without the axis the read goes under the service account, as before.
		$supersetUser = null;
		if (Feature::isTablePermissionsEnabled())
		{
			$supersetUser = ($this->findSupersetUser)($userId);
			if ($supersetUser === null)
			{
				return Refusal::error(FailureCode::AccessDenied, 'A Superset user is required to read BI data.');
			}
		}

		$response = IntegratorFactory::getInstance()->getDashboardOverview(
			$supersetUser,
			CompanyStructureFullAccessPolicy::forUser($userId),
			$externalId,
			$supersetFilters,
			$urlParamsResult->getData()['urlParams'],
		);
		if ($response->hasErrors())
		{
			return Refusal::dashboardReadFailure(
				$response,
				['stage' => 'get_dashboard_meta.overview', 'dashboard_id' => $dashboardId, 'user_id' => $userId],
			);
		}

		$rawData = $response->getData();
		if ($rawData === null)
		{
			return Refusal::unavailableDashboard(
				[new Error('Empty response from /overview')],
				['stage' => 'get_dashboard_meta.overview_empty', 'dashboard_id' => $dashboardId, 'user_id' => $userId],
			);
		}

		$callerFiltersEcho = [];
		foreach ($resolvedFilters as $filter)
		{
			$callerFiltersEcho[] = [
				'name' => $filter['name'] ?? '',
				'value' => $filter['value'] ?? null,
			];
		}

		$meta = [];
		$serverPeriod = $rawData['meta']['period'] ?? null;
		if (is_array($serverPeriod) && !empty($serverPeriod['from']) && !empty($serverPeriod['to']))
		{
			$meta['period'] = [
				'from' => (string)$serverPeriod['from'],
				'to' => (string)$serverPeriod['to'],
			];
		}

		// On big dashboards Superset stats only the first N charts; the rest come
		// back as metadata with `stats_omitted`. Surface the count so the model
		// knows to drill into the rest via get_chart_data.
		if (isset($rawData['meta']['charts_with_stats']))
		{
			$meta['charts_with_stats'] = (int)$rawData['meta']['charts_with_stats'];
			$meta['charts_total'] = (int)($rawData['meta']['charts_total'] ?? 0);
		}

		$head = [
			'id' => $dashboardId,
			'title' => (string)$dashboard->getTitle(),
		];
		if (
			$actor->privateChatRead
			&& AppliedFilters::needsPeriodConfirmation($dashboardDto->nativeFilterConfig, $callerFiltersEcho, $meta)
		)
		{
			$head['periodNeedsConfirmation'] = true;
		}
		$description = DashboardDescription::read($dashboardId);
		if ($description !== null)
		{
			$head['description'] = $description;
		}
		$charts = self::pickAllowedFields(self::markNoAccessCharts($rawData['charts'] ?? []), self::CHART_FIELDS);
		$skeleton = [
			'dashboard' => $head,
			'caller_filters' => $callerFiltersEcho,
			'charts' => $charts,
			'available_filters' => self::normalizeFilters($rawData['available_filters'] ?? [], $charts),
		];
		if (!empty($meta))
		{
			$skeleton['meta'] = $meta;
		}

		if (!empty($rawData['filter_coverage']))
		{
			$skeleton['filter_coverage'] = $rawData['filter_coverage'];
		}

		if ($actor->privateChatRead)
		{
			$skeleton['dashboard'] += ReportSliceLink::fields(
				$dashboardId,
				$resolvedFilters,
				$urlParamsResult->getData()['urlParams'],
				array_filter($skeleton['charts'], static fn(array $chart) => !empty($chart['stats'])),
				$rawData,
				$dashboardDto->nativeFilterConfig,
			);
		}

		return (new Result())->setData($skeleton);
	}

	private static function normalizeFilters(array $items, array $charts): array
	{
		$filters = self::pickAllowedFields($items, [...self::FILTER_FIELDS, 'chart_ids']);
		$availableChartIds = array_fill_keys(array_column($charts, 'id'), true);
		foreach ($filters as &$filter)
		{
			$rawIds = $filter['chart_ids'] ?? null;
			unset($filter['chart_ids']);
			if (!is_array($rawIds) || !array_is_list($rawIds))
			{
				continue;
			}

			$chartIds = [];
			foreach ($rawIds as $id)
			{
				if (!is_int($id) || $id <= 0)
				{
					continue 2;
				}
				if (isset($availableChartIds[$id]))
				{
					$chartIds[$id] = $id;
				}
			}
			sort($chartIds, SORT_NUMERIC);
			$filter['chartIds'] = $chartIds;
		}
		unset($filter);

		return $filters;
	}

	/**
	 * A chart closed by the table rights of the caller comes without stats; the flag tells the model so,
	 * instead of leaving it to read an empty chart.
	 */
	private static function markNoAccessCharts(array $charts): array
	{
		foreach ($charts as $key => $chart)
		{
			if (!is_array($chart))
			{
				continue;
			}
			unset($charts[$key]['error']);
			if (ActAsFailure::isChartAccessDenied($chart))
			{
				$charts[$key]['no_access'] = true;
				continue;
			}
			$error = Refusal::chartError($chart, [
				'stage' => 'get_dashboard.chart_error', 'chart_id' => $chart['id'] ?? 0,
			]);
			if ($error !== null)
			{
				$charts[$key]['error'] = $error;
			}
		}

		return $charts;
	}

	/**
	 * @param string[] $allowed
	 */
	private static function pickAllowedFields(array $items, array $allowed): array
	{
		$result = [];
		foreach ($items as $item)
		{
			if (!is_array($item))
			{
				continue;
			}

			$picked = [];
			foreach ($allowed as $field)
			{
				if (array_key_exists($field, $item))
				{
					$picked[$field] = $item[$field];
				}
			}
			$result[] = $picked;
		}

		return $result;
	}
}
