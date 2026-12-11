<?php

namespace Bitrix\Superset\Public\Providers;

use Bitrix\Main\Result;
use Bitrix\Superset\Internal\Services\ChartImageService;
use Bitrix\Superset\Public\Dto\SupersetUserReferenceDto;
use Bitrix\Superset\Public\Support\AbstractPublicEntryPoint;

/**
 * PNG pictures of charts rendered by Superset.
 *
 * Success data: `image` (base64 PNG), `contentType`, `width`, `height`, `pixelRatio`, `rendererVersion`.
 * A refusal of Superset keeps its code (`CHART_IMAGE_*`, act-as, `table_access_denied`) and `httpStatus`.
 *
 * Values are passed to Superset as they are. It takes numbers and booleans of JSON only and refuses
 * any other value, a string of digits among them, with `CHART_IMAGE_INVALID_INPUT`.
 */
final class ChartImageProvider extends AbstractPublicEntryPoint
{
	private const WIDGET_PARAMS = [
		'applied_filters',
		'extra_form_data',
		'url_params',
		'width',
		'height',
		'pixel_ratio',
		'locale',
		'force',
	];
	/** An empty PHP array is encoded as a JSON list, which Superset refuses where it waits for an object. */
	private const OMITTED_WHEN_EMPTY = [
		'extra_form_data',
		'url_params',
	];
	private const VIEW_PARAMS = [
		'width',
		'height',
		'pixel_ratio',
		'locale',
	];

	/**
	 * Picture of a chart of a dashboard with the filters of the dashboard applied.
	 *
	 * @param array{
	 *     applied_filters?: array<int, array>,
	 *     extra_form_data?: array,
	 *     url_params?: array{
	 *         current_user?: int,
	 *         workflow_template_id?: int,
	 *         tasks_flows_flow_id?: int,
	 *     },
	 *     width?: int,
	 *     height?: int,
	 *     pixel_ratio?: int|float,
	 *     locale?: string,
	 *     force?: bool,
	 * } $params other keys are dropped.
	 * @param SupersetUserReferenceDto|null $user When set, Superset reads the data as this user (act-as).
	 */
	public function getWidgetImage(
		int $dashboardId,
		int $chartId,
		array $params = [],
		?SupersetUserReferenceDto $user = null,
	): Result
	{
		$payload = [
			'dashboard_id' => $dashboardId,
			'chart_id' => $chartId,
		];
		$payload += array_intersect_key($params, array_flip(self::WIDGET_PARAMS));
		foreach (self::OMITTED_WHEN_EMPTY as $key)
		{
			if (empty($payload[$key]))
			{
				unset($payload[$key]);
			}
		}

		return $this->getService()->renderWidget($payload, $user?->getLogin());
	}

	/**
	 * Picture of a chart drawn from the data of the request; no data of Superset is read.
	 *
	 * @param array{
	 *     type: string,
	 *     title?: string,
	 *     x?: array{name?: string, type?: string, values: array<int, string|int|float>},
	 *     series: array<int, array{name: string, values: array<int, int|float|null>, unit?: string}>,
	 *     palette_id?: int|string|null,
	 * } $chart passed to Superset as it is.
	 * @param array{
	 *     width?: int,
	 *     height?: int,
	 *     pixel_ratio?: int|float,
	 *     locale?: string,
	 * } $view other keys are dropped.
	 * @param SupersetUserReferenceDto|null $user When set, Superset renders the picture as this user (act-as).
	 */
	public function getFreeImage(array $chart, array $view = [], ?SupersetUserReferenceDto $user = null): Result
	{
		$payload = array_replace($chart, array_intersect_key($view, array_flip(self::VIEW_PARAMS)));

		return $this->getService()->renderFree($payload, $user?->getLogin());
	}

	private function getService(): ChartImageService
	{
		return new ChartImageService($this->server, $this->connector);
	}
}
