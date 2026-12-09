<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Service\AnnualSummary\Cowork;

use Bitrix\Main\Web\Http\Response;
use Bitrix\Main\Web\Http\ResponseBuilder;

final class CoworkSummaryResponseBuilder extends ResponseBuilder
{
	private ?Response $lastResponse = null;

	public function createFromString(string $response): Response
	{
		$this->lastResponse = parent::createFromString($response);

		return $this->lastResponse;
	}

	public function getLastBodySize(): ?int
	{
		return $this->lastResponse?->getBody()->getSize();
	}
}
