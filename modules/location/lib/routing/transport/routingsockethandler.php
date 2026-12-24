<?php

namespace Bitrix\Location\Routing\Transport;

use Bitrix\Main\Web\Http\Socket\Handler;
use Psr\Http\Message\RequestInterface;

/** @internal */
final class RoutingSocketHandler extends Handler
{
	public static function setDeadline(Handler $handler, RequestInterface $request, float $deadline): void
	{
		// Keep Main's configured HTTP handler, proxy address and TLS context.
		$handler->socket = new RoutingSocketStream($handler->getSocket(), $request, $deadline);
	}
}
