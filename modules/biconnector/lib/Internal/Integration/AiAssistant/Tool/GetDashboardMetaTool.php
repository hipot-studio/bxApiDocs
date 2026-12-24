<?php

namespace Bitrix\BIConnector\Internal\Integration\AiAssistant\Tool;

use Bitrix\AiAssistant\Request\Dto\RequestSubjectDto;
use Bitrix\BIConnector\Superset\Dashboard\ReportSliceLink;
use Bitrix\BIConnector\Access\Superset\CompanyStructureFullAccessPolicy;
use Bitrix\BIConnector\Integration\Superset\Integrator\ActAsFailure;
use Bitrix\BIConnector\Integration\Superset\Integrator\IntegratorFactory;
use Bitrix\BIConnector\Internal\Feature\FlagGate;
use Bitrix\BIConnector\Internal\Integration\AiAssistant\Filter\AppliedFilters;
use Bitrix\BIConnector\Internal\Integration\AiAssistant\Operation\OperationImpact;
use Bitrix\BIConnector\Internal\Integration\AiAssistant\UrlParameter\UrlParameters;
use Bitrix\BIConnector\Internal\Operation\Builder\Argument\BuilderArgumentContract;
use Bitrix\BIConnector\Internal\Operation\Builder\Actor;
use Bitrix\BIConnector\Internal\Operation\Builder\Channel;
use Bitrix\BIConnector\Internal\Operation\Builder\Refusal;
use Bitrix\BIConnector\Internal\Operation\Builder\Dashboard\GetDashboardOperation;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Loader;

final class GetDashboardMetaTool extends BaseSubjectAwareBiTool
{
	private const CHART_FIELDS = [
		'id', 'name', 'kind', 'viz_label', 'tab_path', 'description', 'stats', 'stats_omitted', 'column_descriptions',
		'no_access', 'error',
	];

	private const FILTER_FIELDS = [
		'name', 'kind', 'column', 'default', 'passthrough', 'allowed_values',
	];

	public function getName(): string
	{
		return 'get_dashboard_meta';
	}

	public function getImpact(): OperationImpact
	{
		return OperationImpact::Read;
	}

	public function getDescription(): string
	{
		return 'Fetches a BI dashboard SKELETON — structure, chart list with semantic tags and '
			. 'numeric aggregates (stats), and the list of available filters. No row-level data. '
			. 'Aggregates read data. On the first call, even to inspect structure, pass '
			. 'appliedFilters=[{"name":"period","value":{"from":"YYYY-MM-DD","to":"YYYY-MM-DD"}}]. '
			. 'If the user gave no dates, use one day for this call, without a SQL period ladder. '
			. 'Tell the user the chosen period; it may differ from the period in the interface. '
			. 'If it has no data, say so and offer another period; do not widen it automatically. '
			. 'Use this as the FIRST call after list_dashboards to decide what to drill into. '
			. 'Each chart carries: `id`, `name`, `kind` (one of scalar/gauge/timeseries/categorical/'
			. 'ranked_list/geo/other), `tab_path` (breadcrumb like "По исполнителям / Сотрудники"), '
			. 'optional `description`, `stats` with row_count plus per-column min/max/avg/sum/count/stddev '
			. 'for numeric columns, and `column_descriptions` listing every projected column with its type '
			. '(`number`/`string`/`date`/`bool`/`metric`) and an optional `is_percent` flag for metrics '
			. 'stored as ratios (0..1) but displayed as percents. `available_filters` lists dashboard '
			. 'filters with `kind` (date_range / values_list / grain); for `values_list` use '
			. 'get_filter_values to fetch actual values. If the user needs concrete rows (names, '
			. 'top-N items) — pick chart ids from the response and call get_chart_data. '
			. 'Do NOT call this tool for row-level data (use get_chart_data), for filter-value '
			. 'discovery (use get_filter_values). Reuse the structure; stats depend on the period, '
			. 'appliedFilters and urlParams. Do not repeat calls with identical arguments. '
			. 'After changing arguments, read fresh stats instead of reusing previous numbers. '
			. 'A chart with `no_access: true` is closed by the access rights of the user: answer by the '
			. 'other charts, say this one is not available to the user, and do not request its data. '
			. 'Chart `error`, when present, contains {`code`, `message`}: the chart could not be loaded and has no stats. '
			. 'Answer by the other charts and say this one failed.';
	}

	public function getInputSchema(): array
	{
		return BuilderArgumentContract::schema(
			BuilderArgumentContract::methodForTool($this->getName()),
			'mcp',
			[
				'dashboardId' => 'Dashboard ID from the list_dashboards tool result.',
				'appliedFilters' => 'Filters to apply. Each entry has `name` and `value`. '
					. 'Use name="period" with value={"from":"YYYY-MM-DD","to":"YYYY-MM-DD"} for date range. '
					. 'For column filters use the column name from `available_filters[].column`.',
				'appliedFilters[].name' => 'Filter name: "period" for date range, or a column name for column filters.',
				'appliedFilters[].value' => 'For period: {"from":"YYYY-MM-DD","to":"YYYY-MM-DD"}. '
					. 'For column filters: array of allowed values.',
				'urlParams' => 'URL parameters for parameterized dashboards, for example '
					. '{"tasks_flows_flow_id":28}. Global parameters are injected server-side; do not pass them.',
			],
		);
	}

	protected function executeStructured(int $userId, ?RequestSubjectDto $subject, array $args): array
	{
		// A digest run keeps the previous path: its time budget and failure journal live there only.
		if (
			!(new FlagGate())->isEnabled(FlagGate::BUILDER_MCP_OPERATIONS, $userId)
			|| (new PinnedArgumentResolver())->findRunId($subject) !== null
		)
		{
			return $this->legacyExecuteStructured($userId, $subject, $args);
		}

		self::requireBiconnectorModule();

		// Resolved per call: aiassistant keeps a tool as a process-wide singleton.
		$result = ServiceLocator::getInstance()->get(GetDashboardOperation::class)->execute(
			(int)$args['dashboardId'],
			$args['appliedFilters'] ?? [],
			is_array($args['urlParams'] ?? null) ? $args['urlParams'] : [],
			new Actor($userId, Channel::Mcp, self::isPrivateChatRead($subject)),
		);
		if (!$result->isSuccess())
		{
			throw self::toMcpException(OperationRefusal::forTool($result));
		}

		return $result->getData();
	}

	private function legacyExecuteStructured(int $userId, ?RequestSubjectDto $subject, array $args): array
	{
		Loader::includeModule('biconnector');

		$dashboardId = (int)$args['dashboardId'];
		$callerFilters = $args['appliedFilters'] ?? [];
		$urlParamOverrides = is_array($args['urlParams'] ?? null) ? $args['urlParams'] : [];

		$loadResult = $this->loadReadyDashboard($dashboardId, $userId);
		if (!$loadResult->isSuccess())
		{
			throw self::toMcpException($loadResult);
		}
		$dashboard = $loadResult->getData()['dashboard'];
		$externalId = (int)$dashboard->getExternalId();

		$pinnedArguments = new PinnedArgumentResolver();
		$runId = $pinnedArguments->beginRunCall($subject, $userId, $this->getName());
		$budget = DigestCallBudget::start($runId);

		$filters = new AppliedFilters($userId);
		// The dashboard config is needed even without caller filters: a dashboard with
		// its own period default in the builder must not get the portal period on top of it.
		$dashboardDtoResp = IntegratorFactory::getInstance()->getDashboardById(
			$externalId,
			$budget->getStreamTimeout(0),
			arbitrateServiceFailure: $runId === null,
		);
		if ($dashboardDtoResp->hasErrors() || !$dashboardDtoResp->getData())
		{
			$context = ['stage' => 'get_dashboard_meta.dashboard_metadata', 'dashboard_id' => $dashboardId, 'user_id' => $userId];

			throw $pinnedArguments->findRunFailure($runId, $userId, $dashboardDtoResp, $context)
				?? self::integratorFailureException($dashboardDtoResp, $context);
		}
		$dashboardDto = $dashboardDtoResp->getData();
		if (!empty($callerFilters))
		{
			$validateResult = $filters->validate($dashboardDto, $callerFilters);
			if (!$validateResult->isSuccess())
			{
				throw self::toMcpException($validateResult);
			}
		}
		$resolveResult = $filters->resolve($dashboard, $dashboardDto, $callerFilters);
		if (!$resolveResult->isSuccess())
		{
			throw self::toMcpException($resolveResult);
		}
		$appliedFilters = $resolveResult->getData()['filters'];
		$supersetFilters = $filters->convertToSupersetExtraFormData($appliedFilters);

		$urlParamsResult = (new UrlParameters($userId))->resolve($dashboardId, $urlParamOverrides);
		if (!$urlParamsResult->isSuccess())
		{
			throw self::toMcpException($urlParamsResult);
		}
		$urlParams = $urlParamsResult->getData()['urlParams'];

		$exhausted = $pinnedArguments->findExhaustedBudget(
			$runId,
			$userId,
			$budget,
			['stage' => 'get_dashboard_meta.overview', 'dashboard_id' => $dashboardId, 'user_id' => $userId],
		);
		if ($exhausted !== null)
		{
			throw $exhausted;
		}

		$response = IntegratorFactory::getInstance()->getDashboardOverview(
			self::findActAsUser($userId),
			CompanyStructureFullAccessPolicy::forUser($userId),
			$externalId,
			$supersetFilters,
			$urlParams,
			$budget->getStreamTimeout(60 * 5),
			arbitrateServiceFailure: $runId === null,
		);
		if ($response->hasErrors())
		{
			$context = ['stage' => 'get_dashboard_meta.overview', 'dashboard_id' => $dashboardId, 'user_id' => $userId];

			throw $pinnedArguments->findRunFailure($runId, $userId, $response, $context)
				?? self::dashboardReadFailureException($response, $context);
		}

		$rawData = $response->getData();
		if ($rawData === null)
		{
			throw self::unavailableDashboardException(
				[new \Bitrix\Main\Error('Empty response from /overview')],
				['stage' => 'get_dashboard_meta.overview_empty', 'dashboard_id' => $dashboardId, 'user_id' => $userId],
			);
		}

		$callerFiltersEcho = [];
		foreach ($appliedFilters as $filter)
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

		$charts = self::markNoAccessCharts($rawData['charts'] ?? []);
		$result = [
			'dashboard' => [
				'id' => $dashboardId,
				'title' => (string)$dashboard->getTitle(),
			],
			'caller_filters' => $callerFiltersEcho,
			'charts' => self::pickAllowedFields($charts, self::CHART_FIELDS),
			'available_filters' => self::pickAllowedFields($rawData['available_filters'] ?? [], self::FILTER_FIELDS),
		];
		if (!empty($meta))
		{
			$result['meta'] = $meta;
		}

		if (!empty($rawData['filter_coverage']))
		{
			$result['filter_coverage'] = $rawData['filter_coverage'];
		}

		if (self::isPrivateChatRead($subject))
		{
			if (AppliedFilters::needsPeriodConfirmation($dashboardDto->nativeFilterConfig, $callerFiltersEcho, $meta))
			{
				$result['dashboard']['periodNeedsConfirmation'] = true;
			}
			$result['dashboard'] += ReportSliceLink::fields(
				$dashboardId,
				$appliedFilters,
				$urlParams,
				array_filter($result['charts'], static fn(array $chart) => !empty($chart['stats'])),
				$rawData,
				$dashboardDto->nativeFilterConfig,
			);
		}

		$pinnedArguments->completeRunCall($runId, $userId, self::hasChartStats($charts));

		return $result;
	}

	/**
	 * Numbers of at least one chart reached the model; a structure of the report alone is no data to summarize.
	 */
	private static function hasChartStats(array $charts): bool
	{
		foreach ($charts as $chart)
		{
			if (is_array($chart) && !empty($chart['stats']) && empty($chart['no_access']))
			{
				return true;
			}
		}

		return false;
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
				'stage' => 'get_dashboard_meta.chart_error', 'chart_id' => $chart['id'] ?? 0,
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
