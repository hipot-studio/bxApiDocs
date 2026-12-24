<?php

namespace Bitrix\Location\Routing\Transport;

use Bitrix\Main\Web\Http;
use Bitrix\Main\Web\HttpClient;
use Psr\Http\Message\RequestInterface;

/** @internal */
final class RoutingHttpClient extends HttpClient
{
	private readonly float $deadline;

	public function __construct(int $seconds, array $options)
	{
		$this->deadline = hrtime(true) / 1e9 + $seconds;
		parent::__construct($options);
	}

	protected function createHandler(RequestInterface $request, bool $async = false)
	{
		$handler = parent::createHandler($request, $async);
		$remaining = $this->deadline - hrtime(true) / 1e9;
		if ($remaining <= 0)
		{
			throw new Http\NetworkException($request, 'Routing request timed out.');
		}
		if ($handler instanceof Http\Curl\Handler)
		{
			$milliseconds = max(1, (int)($remaining * 1000));
			if (!curl_setopt($handler->getHandle(), CURLOPT_TIMEOUT_MS, $milliseconds))
			{
				throw new Http\NetworkException($request, 'Unable to configure routing HTTP client.');
			}
		}
		else
		{
			RoutingSocketHandler::setDeadline($handler, $request, $this->deadline);
		}

		return $handler;
	}
}
