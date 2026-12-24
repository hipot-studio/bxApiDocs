<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Logging;

use Bitrix\Main\Context;
use Bitrix\Main\UuidGenerator;

class TraceIdProvider
{
	public const TRACE_HEADER = 'X-BX-Trace-Id';

	protected string $traceId;

	public function __construct(?string $traceId = null)
	{
		$request = Context::getCurrent()?->getRequest();
		$traceId = $traceId ?? $request->getHeader(self::TRACE_HEADER);

		if (empty($traceId))
		{
			$traceId = $this->generateUuidV4();
		}

		$response = Context::getCurrent()?->getResponse();

		if (!empty($response))
		{
			$response->addHeader(self::TRACE_HEADER, $traceId);
		}

		$this->traceId = $traceId;
	}

	public function getTraceId(): string
	{
		return $this->traceId;
	}

	public function getHeaderName(): string
	{
		return self::TRACE_HEADER;
	}

	protected function generateUuidV4(): string
	{
		return UuidGenerator::generateV4();
	}
}
