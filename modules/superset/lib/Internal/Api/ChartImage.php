<?php

namespace Bitrix\Superset\Internal\Api;

use Bitrix\Superset\Internal\Connector\SupersetInstance;
use Bitrix\Superset\Internal\RequestResult;

/**
 * Chart pictures rendered by Superset: a chart of a dashboard or a chart drawn from the data given in the request.
 */
class ChartImage
{
	private const WIDGET_API_LINK = '/api/v1/bitrix/chart_image/widget';
	private const FREE_API_LINK = '/api/v1/bitrix/chart_image/free';

	public function __construct(private readonly SupersetInstance $connector)
	{
	}

	/**
	 * @param array $payload dashboard_id, chart_id, filters and canvas of the picture
	 */
	public function renderWidget(array $payload): RequestResult
	{
		return $this->connector->post(self::WIDGET_API_LINK, $payload);
	}

	/**
	 * @param array $payload chart description (type, title, x, series, palette_id) and canvas of the picture
	 */
	public function renderFree(array $payload): RequestResult
	{
		return $this->connector->post(self::FREE_API_LINK, $payload);
	}
}
