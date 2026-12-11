<?php

namespace Bitrix\BIConnector\Infrastructure\Rest\Support;

use Bitrix\Main\HttpRequest;

/**
 * The SQL of a builder method as the caller sent it, for a controller of REST V3.
 *
 * The Proactive Filter (WAF) rewrites SQL keywords (SELECT -> SEL ECT) in the JSON of the request it guards,
 * and the arguments of the action are bound from the filtered values; the value before the filter is taken,
 * as the tools execute_sql and create_dataset_from_sql take it. An item of a batch is a request built in-process
 * from values already filtered, so it has nothing older to give and its own value is taken.
 */
trait SqlBeforeProactiveFilter
{
	private function getSqlBeforeProactiveFilter(string $fallback): string
	{
		$httpRequest = $this->getRequest();
		$sql = $httpRequest instanceof HttpRequest ? $httpRequest->getJsonList()->getRaw('sql') : null;

		return is_string($sql) ? $sql : $fallback;
	}
}
