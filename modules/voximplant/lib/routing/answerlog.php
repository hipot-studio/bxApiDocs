<?php

namespace Bitrix\Voximplant\Routing;

use Bitrix\Main\Diag\FileLogger;
use Bitrix\Main\Diag\LoggerFactory;
use Psr\Log\LoggerInterface;

/**
 * Writes the outcome of the operator answer flow (voximplant.call.answer, voximplant.call.sendReady).
 *
 * Errors are always written: to the logger configured in .settings.php or to the module log file.
 * Successful calls are written only when a logger is configured.
 */
final class AnswerLog
{
	public const LOGGER_ID = 'voximplant.call.answer';

	private ?LoggerInterface $logger;

	/**
	 * @param LoggerInterface|null $logger Logger to use; the logger configured for LOGGER_ID is used if omitted.
	 */
	public function __construct(?LoggerInterface $logger = null)
	{
		$this->logger = $logger ?? (new LoggerFactory(false))->createById(
			self::LOGGER_ID,
			isCheckEnabledFromRegistry: false,
			returnDefaultLoggerIfNotExists: false,
		);
	}

	/**
	 * @param string $method Short name of the REST method: answer or sendReady.
	 * @param string $callId Id of the call.
	 * @param int $userId Id of the operator.
	 * @param string|null $callStatus Status of the call at the moment of the check.
	 * @param string|null $errorCode Error code or null on success.
	 * @param int $durationMs Duration of the method in milliseconds.
	 * @param array $debug Client debug info; sdkInitMs is written if present.
	 * @return void
	 */
	public function write(
		string $method,
		string $callId,
		int $userId,
		?string $callStatus,
		?string $errorCode,
		int $durationMs,
		array $debug = []
	): void
	{
		$isError = $errorCode !== null;
		if (!$isError && $this->logger === null)
		{
			return;
		}

		$message = sprintf(
			'{date} voximplant.call.%s: CALL_ID=%s USER_ID=%d STATUS=%s RESULT=%s MS=%d',
			$this->sanitize($method),
			$this->sanitize($callId),
			$userId,
			$this->sanitize($callStatus ?? '-'),
			$this->sanitize($errorCode ?? 'OK'),
			$durationMs
		);
		if (isset($debug['sdkInitMs']) && is_numeric($debug['sdkInitMs']))
		{
			$message .= ' SDK_MS=' . (int)$debug['sdkInitMs'];
		}
		// FileLogger appends nothing by itself, so the record carries its own line break.
		$message .= "\n";

		$logger = $this->logger ?? $this->getFallbackLogger();
		if ($isError)
		{
			$logger->error($message);
		}
		else
		{
			$logger->info($message);
		}
	}

	private function sanitize(string $value): string
	{
		// Values may come from the request; keep one record per line.
		return (string)preg_replace('/[\x00-\x1F\x7F\s]+/', '_', $value);
	}

	private function getFallbackLogger(): LoggerInterface
	{
		$path = ($_SERVER['DOCUMENT_ROOT'] ?? '') . '/bitrix/modules/voximplant.log';

		return new FileLogger($path);
	}
}
