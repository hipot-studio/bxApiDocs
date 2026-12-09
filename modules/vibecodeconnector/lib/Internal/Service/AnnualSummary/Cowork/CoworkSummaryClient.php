<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Service\AnnualSummary\Cowork;

use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Main\Web\HttpClient;
use Bitrix\Vibecodeconnector\Internal\Service\Vibecode\AbstractMicroserviceClient;

final class CoworkSummaryClient extends AbstractMicroserviceClient
{
	public const RESPONSE_BODY_LENGTH_MAX = 10 * 1024 * 1024;

	private const ACTION = 'annualSummary.cowork.get';
	private const PROTOCOL_ERROR = 'PROTOCOL_ERROR';
	private const HTTP_OK = 200;

	private ?CoworkSummaryResponseBuilder $responseBuilder = null;
	private bool $lastRequestFailed = false;
	private bool $lastResponseTooLarge = false;

	public function fetch(int $year): Result
	{
		$this->responseBuilder = null;
		$this->lastRequestFailed = false;
		$this->lastResponseTooLarge = false;

		return $this->performRequest(self::ACTION, ['year' => $year]);
	}

	public function isLastRequestFailed(): bool
	{
		return $this->lastRequestFailed;
	}

	public function isLastResponseTooLarge(): bool
	{
		return $this->lastResponseTooLarge;
	}

	public function getHttpClientParameters(): array
	{
		return array_replace(parent::getHttpClientParameters(), [
			'bodyLengthMax' => self::RESPONSE_BODY_LENGTH_MAX,
		]);
	}

	protected function buildHttpClient(): HttpClient
	{
		$httpClient = parent::buildHttpClient();
		$httpClient->setBodyLengthMax(self::RESPONSE_BODY_LENGTH_MAX);

		$this->responseBuilder = new CoworkSummaryResponseBuilder();
		$httpClient->setResponseBuilder($this->responseBuilder);

		return $httpClient;
	}

	protected function buildResult(HttpClient $httpClient, bool $requestResult): Result
	{
		$this->lastRequestFailed = !$requestResult;
		$receivedBodySize = $this->responseBuilder?->getLastBodySize() ?? 0;
		$this->lastResponseTooLarge = !$requestResult && $receivedBodySize > self::RESPONSE_BODY_LENGTH_MAX;

		return parent::buildResult($httpClient, $requestResult);
	}

	protected function createAnswerForJsonResponse($queryResult, $response, $errors, $status): Result
	{
		if (!$queryResult)
		{
			return parent::createAnswerForJsonResponse($queryResult, $response, $errors, $status);
		}

		if ((int)$status === self::HTTP_OK)
		{
			if ($this->hasUsersOtherThanJsonArray($response))
			{
				return (new Result())->addError(new Error('Invalid Vibecode response', self::PROTOCOL_ERROR));
			}

			return parent::createAnswerForJsonResponse($queryResult, $response, $errors, $status);
		}

		$envelope = parent::createAnswerForJsonResponse($queryResult, $response, $errors, self::HTTP_OK);
		$firstError = $envelope->getErrors()[0] ?? null;
		if ($firstError !== null && $firstError->getCode() !== self::PROTOCOL_ERROR)
		{
			return $envelope;
		}

		return parent::createAnswerForJsonResponse($queryResult, $response, $errors, $status);
	}

	private function hasUsersOtherThanJsonArray(mixed $response): bool
	{
		if (!is_string($response))
		{
			return false;
		}

		try
		{
			$payload = json_decode($response, false, 512, JSON_THROW_ON_ERROR);
		}
		catch (\JsonException)
		{
			return false;
		}

		$data = $payload instanceof \stdClass ? ($payload->data ?? null) : null;
		if (!$data instanceof \stdClass || !property_exists($data, 'users'))
		{
			return false;
		}

		return !is_array($data->users);
	}
}
