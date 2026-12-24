<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\ScheduledTask\Service;

use Bitrix\AiAssistant\Facade\TracedLogger;
use Bitrix\Main\DI\ServiceLocator;

class ScheduledTaskStateExtractor
{
	/**
	 * Measured as JSON with escaped unicode, the same way the AI service limits triggerInfo.
	 */
	public const STATE_MAX_BYTES = 65536;
	public const STATE_MAX_DEPTH = 64;

	public const STATE_KEY = 'scheduledTaskState';
	/**
	 * Carries the already validated state through CALLBACK_PAYLOAD: the payload is decoded
	 * associatively, and only the encoded string keeps the shape of JSON objects.
	 */
	public const VALIDATED_STATE_KEY = 'scheduledTaskStateValidated';
	/**
	 * Marks a state decoded from the raw callback body without assoc, where an array is always a JSON list.
	 */
	public const SHAPE_PRESERVED_KEY = 'scheduledTaskStateShapePreserved';

	private const REASON_NOT_OBJECT = 'notObject';
	private const REASON_SEQUENTIAL_KEYS = 'sequentialKeys';
	private const REASON_ENCODE_FAILED = 'encodeFailed';
	private const REASON_EXCEEDS_LIMIT = 'exceedsLimit';
	private const REASON_EXCEEDS_DEPTH = 'exceedsDepth';
	private const REASON_EXCEEDS_PAYLOAD = 'exceedsPayload';

	private ?TracedLogger $logger;

	public function __construct(?TracedLogger $logger = null)
	{
		$this->logger = $logger;
	}

	private function getTracedLogger(): TracedLogger
	{
		return $this->logger ??= ServiceLocator::getInstance()->get(TracedLogger::class);
	}

	/**
	 * Returns the scheduled task state from a successful callback body, encoded for the STATE column.
	 * Null means the stored state must be kept as is.
	 *
	 * @param array|null $responseBody
	 * @param int $taskId
	 * @param int $runId
	 * @return string|null
	 */
	public function extract(?array $responseBody, int $taskId, int $runId): ?string
	{
		$validated = $responseBody[self::VALIDATED_STATE_KEY] ?? null;
		if (is_string($validated))
		{
			return $validated;
		}

		return $this->validate(
			$responseBody[self::STATE_KEY] ?? null,
			$taskId,
			$runId,
			($responseBody[self::SHAPE_PRESERVED_KEY] ?? false) === true,
		);
	}

	/**
	 * Checks a received state value and encodes it for the STATE column.
	 * Null means the value is absent or rejected, and the stored state must be kept as is.
	 * With $isShapePreserved an empty array is a JSON list, not an associatively decoded {}.
	 */
	public function validate(mixed $value, int $taskId, int $runId, bool $isShapePreserved = false): ?string
	{
		if ($value === null)
		{
			return null;
		}

		if (!is_array($value) && !$value instanceof \stdClass)
		{
			$this->logRejection(self::REASON_NOT_OBJECT, $taskId, $runId, $this->measure($value));

			return null;
		}

		// Top-level keys 0..n-1 are indistinguishable from a JSON list once decoded associatively.
		// A JSON list decoded with the shape kept, the empty one included, gets the same reason as any list.
		$topLevel = (array)$value;
		$isJsonList = $isShapePreserved && is_array($value);
		if ($isJsonList || ($topLevel !== [] && array_is_list($topLevel)))
		{
			$this->logRejection(self::REASON_SEQUENTIAL_KEYS, $taskId, $runId, $this->measure($value));

			return null;
		}

		try
		{
			$state = $this->encode($value);
		}
		catch (\JsonException $exception)
		{
			$reason = $exception->getCode() === JSON_ERROR_DEPTH
				? self::REASON_EXCEEDS_DEPTH
				: self::REASON_ENCODE_FAILED
			;
			$this->logRejection($reason, $taskId, $runId, null);

			return null;
		}

		$stateBytes = strlen($state);
		if ($stateBytes > $this->getStateMaxBytes())
		{
			$this->logRejection(self::REASON_EXCEEDS_LIMIT, $taskId, $runId, $stateBytes);

			return null;
		}

		return $state;
	}

	/**
	 * Logs a valid state dropped because the callback payload fits the durable limit only without it.
	 */
	public function logPayloadLimitRejection(
		int $taskId,
		int $runId,
		int $stateBytes,
		int $payloadBytes,
		int $maxPayloadBytes,
	): void
	{
		$this->logRejection(self::REASON_EXCEEDS_PAYLOAD, $taskId, $runId, $stateBytes, [
			'payloadBytes' => $payloadBytes,
			'maxPayloadBytes' => $maxPayloadBytes,
		]);
	}

	protected function getStateMaxBytes(): int
	{
		return self::STATE_MAX_BYTES;
	}

	/**
	 * The stored string is the measured one, so the limit holds for the column value itself.
	 *
	 * @throws \JsonException
	 */
	private function encode(array|\stdClass $value): string
	{
		// An empty array is a {} decoded associatively and must stay an object.
		$forceObject = $value === [] ? JSON_FORCE_OBJECT : 0;

		return json_encode(
			$value,
			JSON_THROW_ON_ERROR | $forceObject,
			self::STATE_MAX_DEPTH,
		);
	}

	private function measure(mixed $value): ?int
	{
		try
		{
			return strlen(json_encode($value, JSON_THROW_ON_ERROR));
		}
		catch (\Throwable)
		{
			return null;
		}
	}

	private function logRejection(
		string $reason,
		int $taskId,
		int $runId,
		?int $stateBytes,
		array $sizes = [],
	): void
	{
		$this->getTracedLogger()->error('Scheduled task state rejected', [
			'reason' => $reason,
			'taskId' => $taskId,
			'runId' => $runId,
			'stateBytes' => $stateBytes,
			...$sizes,
		]);
	}
}
