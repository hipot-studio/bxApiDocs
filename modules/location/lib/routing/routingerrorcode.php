<?php

namespace Bitrix\Location\Routing;

final class RoutingErrorCode
{
	public const ROUTING_UNAVAILABLE = 'ROUTING_UNAVAILABLE';
	public const TOO_MANY_POINTS = 'TOO_MANY_POINTS';
	public const POINT_OUT_OF_COVERAGE = 'POINT_OUT_OF_COVERAGE';
	public const NO_ROUTE = 'NO_ROUTE';
	public const SERVICE_BUSY = 'SERVICE_BUSY';
	public const TIMEOUT = 'TIMEOUT';
	public const INVALID_INPUT = 'INVALID_INPUT';
	public const UPSTREAM_ERROR = 'UPSTREAM_ERROR';
}
