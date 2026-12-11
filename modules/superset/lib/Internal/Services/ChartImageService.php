<?php

namespace Bitrix\Superset\Internal\Services;

use Bitrix\Main;
use Bitrix\Superset\Internal\Api\ChartImage;
use Bitrix\Superset\Internal\HttpStatus;
use Bitrix\Superset\Internal\RequestResult;
use Bitrix\Superset\Internal\Support\AbstractSupersetContext;

/**
 * Pictures of charts rendered by Superset. The payload goes to Superset as it is: chart types are known
 * to the renderer only.
 */
final class ChartImageService extends AbstractSupersetContext
{
	private const WIDGET_STREAM_TIMEOUT = 90;
	private const FREE_STREAM_TIMEOUT = 60;
	private const CONNECT_TIMEOUT = 5;
	private const CHART_IMAGE_ERROR_PATTERN = '/^CHART_IMAGE_[A-Z_]+$/';

	/**
	 * @param string|null $actAsLogin Superset login the picture is rendered for (act-as); null — the service account.
	 */
	public function renderWidget(
		array $payload,
		?string $actAsLogin,
		int $streamTimeout = self::WIDGET_STREAM_TIMEOUT,
	): Main\Result
	{
		if ($actAsLogin === '')
		{
			return $this->createInvalidActAsLoginResult();
		}

		$requestResult = $this->getChartImageApi($actAsLogin, $streamTimeout)->renderWidget($payload);

		return $this->processAnswer($requestResult, $actAsLogin, 'Rendering dashboard chart image');
	}

	/**
	 * @param string|null $actAsLogin Superset login the picture is rendered for (act-as); null — the service account.
	 */
	public function renderFree(
		array $payload,
		?string $actAsLogin,
		int $streamTimeout = self::FREE_STREAM_TIMEOUT,
	): Main\Result
	{
		if ($actAsLogin === '')
		{
			return $this->createInvalidActAsLoginResult();
		}

		$requestResult = $this->getChartImageApi($actAsLogin, $streamTimeout)->renderFree($payload);

		return $this->processAnswer($requestResult, $actAsLogin, 'Rendering chart image');
	}

	private function processAnswer(RequestResult $requestResult, ?string $actAsLogin, string $action): Main\Result
	{
		if ($requestResult->getHttpStatus() !== HttpStatus::OK)
		{
			return $this->createChartImageErrorResult($requestResult)
				?? $this->createRequestErrorResult($requestResult, $action)
			;
		}

		$notApplied = $this->checkActAsApplied($requestResult, $actAsLogin);
		if ($notApplied !== null)
		{
			return $notApplied;
		}

		$image = $this->decode($requestResult->getAnswer())['result'] ?? null;
		if (!$this->isValidImage($image))
		{
			return $this->createErrorResult('Invalid chart image response');
		}

		$result = new Main\Result();
		$result->setData([
			'image' => $image['image'],
			'contentType' => $image['content_type'],
			'width' => $image['width'],
			'height' => $image['height'],
			'pixelRatio' => $image['pixel_ratio'],
			'rendererVersion' => $image['renderer_version'],
		]);

		return $result;
	}

	/**
	 * Keeps the code of a refused picture and the status Superset answered with, so the consumer can tell
	 * a wrong input from a busy renderer or a missing chart.
	 */
	private function createChartImageErrorResult(RequestResult $requestResult): ?Main\Result
	{
		$body = $this->decode($requestResult->getAnswer());
		$errors = is_array($body['errors'] ?? null) ? $body['errors'] : [];
		foreach ($errors as $error)
		{
			$type = is_array($error) ? ($error['error_type'] ?? null) : null;
			if (!is_string($type) || !preg_match(self::CHART_IMAGE_ERROR_PATTERN, $type))
			{
				continue;
			}

			$message = is_string($error['message'] ?? null) && $error['message'] !== ''
				? $error['message']
				: 'Superset refused to render the chart image'
			;

			$result = new Main\Result();
			$result->addError(new Main\Error($message, $type));
			$result->setData(['httpStatus' => $requestResult->getHttpStatus(), 'requestResult' => $requestResult]);

			return $result;
		}

		return null;
	}

	private function isValidImage(mixed $image): bool
	{
		return
			is_array($image)
			&& is_string($image['image'] ?? null)
			&& $image['image'] !== ''
			&& base64_decode($image['image'], true) !== false
			&& is_string($image['content_type'] ?? null)
			&& is_int($image['width'] ?? null)
			&& is_int($image['height'] ?? null)
			&& (is_int($image['pixel_ratio'] ?? null) || is_float($image['pixel_ratio'] ?? null))
			&& is_string($image['renderer_version'] ?? null)
		;
	}

	/**
	 * The timeout bounds the whole call: the CSRF token, a token refresh and the picture share it,
	 * so a hanging instance does not hold the caller longer than that. A short connection timeout leaves
	 * the rest of the time to waiting for the answer, which includes querying the data and rendering.
	 */
	private function getChartImageApi(?string $actAsLogin, int $timeout): ChartImage
	{
		$connector = $this->getConnectorFor($actAsLogin)
			->withSocketTimeout(self::CONNECT_TIMEOUT)
			->withStreamTimeout($timeout)
			->limitTotalTime($timeout)
		;

		return new ChartImage($connector);
	}
}
