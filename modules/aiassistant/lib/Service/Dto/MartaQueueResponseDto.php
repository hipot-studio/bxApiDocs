<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Service\Dto;

use Bitrix\AiAssistant\Exceptions\ValidationException;
use Bitrix\AiAssistant\External\AiNode\Repository\FileOutputRepository;
use Bitrix\AiAssistant\Facade\TracedLogger;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Type\Contract\Arrayable;

class MartaQueueResponseDto implements Arrayable
{
	public const STATUS_SUCCESS = 'success';
	public const STATUS_ERROR = 'error';

	private function __construct(
		public readonly string $uuid,
		public readonly string $status,
		public readonly mixed $output = null,
		public readonly ?string $errorMessage = null,
		public readonly ?int $userId = null,
		public readonly int|string|null $errorCode = null,
		public readonly array $executedTools = [],
		public readonly array $sources = [],
		public readonly ?string $rawOutputJson = null,
		public readonly ?array $fileOutput = null,
	)
	{
	}

	/**
	 * Create DTO from successful Marta AI queue response.
	 *
	 * @throws ValidationException If required fields are missing or invalid
	 */
	public static function fromSuccessArray(array $data, ?string $rawOutputJson = null): self
	{
		self::validateNotEmpty($data);
		self::validateUuid($data['uuid'] ?? null);
		self::validateOutput($data['output'] ?? null);

		$userId = self::extractUserId($data['userId'] ?? null);
		$executedTools = self::extractExecutedTools($data);
		$fileOutput = self::extractFileOutput($data);

		return new self(
			uuid: $data['uuid'],
			status: self::STATUS_SUCCESS,
			output: $data['output'],
			userId: $userId,
			executedTools: $executedTools,
			sources: self::extractSources($data),
			rawOutputJson: $rawOutputJson,
			fileOutput: $fileOutput,
		);
	}

	/**
	 * Create DTO from error Marta AI queue response.
	 *
	 * Accepted formats:
	 *   Full format:    {uuid, output, status, errorMessage, errorCode}
	 *   Minimal format: {uuid, error, errorCode}
	 *
	 * - 'errorMessage' is preferred over 'error' when both are present.
	 * - 'output' keeps string or array values; other formats are ignored.
	 * - 'status' is always set to 'error' (input value is ignored).
	 *
	 * @throws ValidationException If required fields are missing or invalid
	 */
	public static function fromErrorArray(array $data): self
	{
		self::validateNotEmpty($data);
		self::validateUuid($data['uuid'] ?? null);

		$errorMessage = self::extractErrorMessage($data);
		if ($errorMessage === null)
		{
			throw new ValidationException('Invalid or missing errorMessage field');
		}

		$output = self::extractOutput($data);
		$userId = self::extractUserId($data['userId'] ?? null);
		$errorCode = self::extractErrorCode($data['errorCode'] ?? null);

		return new self(
			uuid: $data['uuid'],
			status: self::STATUS_ERROR,
			output: $output,
			errorMessage: $errorMessage,
			userId: $userId,
			errorCode: $errorCode,
			executedTools: self::extractExecutedTools($data),
			sources: self::extractSources($data),
		);
	}

	public function toArray(): array
	{
		$result = [
			'uuid' => $this->uuid,
			'status' => $this->status,
		];

		if ($this->output !== null)
		{
			$result['output'] = $this->output;
		}

		if ($this->errorMessage !== null)
		{
			$result['errorMessage'] = $this->errorMessage;
		}

		if ($this->userId !== null)
		{
			$result['userId'] = $this->userId;
		}

		if ($this->errorCode !== null)
		{
			$result['errorCode'] = $this->errorCode;
		}

		if ($this->executedTools !== [])
		{
			$result['executedTools'] = $this->executedTools;
		}

		if ($this->sources !== [])
		{
			$result['sources'] = $this->sources;
		}

		if ($this->rawOutputJson !== null)
		{
			$result['rawOutputJson'] = $this->rawOutputJson;
		}
		if ($this->fileOutput !== null)
		{
			$result['fileOutput'] = $this->fileOutput;
		}

		return $result;
	}

	public function withUserId(int $userId): self
	{
		return new self(
			uuid: $this->uuid,
			status: $this->status,
			output: $this->output,
			errorMessage: $this->errorMessage,
			userId: $userId,
			errorCode: $this->errorCode,
			executedTools: $this->executedTools,
			sources: $this->sources,
			rawOutputJson: $this->rawOutputJson,
			fileOutput: $this->fileOutput,
		);
	}

	public function isSuccess(): bool
	{
		return $this->status === self::STATUS_SUCCESS;
	}

	public function isError(): bool
	{
		return $this->status === self::STATUS_ERROR;
	}

	private static function validateNotEmpty(array $data): void
	{
		if (empty($data))
		{
			throw new ValidationException('Response data cannot be empty');
		}
	}

	private static function validateUuid(mixed $uuid): void
	{
		if (!isset($uuid) || !is_string($uuid) || trim($uuid) === '')
		{
			throw new ValidationException('Invalid or missing uuid field');
		}
	}

	private static function validateOutput(mixed $output): void
	{
		if (!isset($output))
		{
			throw new ValidationException('Missing required output field');
		}
	}

	private static function extractUserId(mixed $userId): ?int
	{
		$id = filter_var($userId ?? null, FILTER_VALIDATE_INT);

		return ($id !== false && $id >= 0) ? $id : null;
	}

	private static function extractErrorMessage(array $data): ?string
	{
		if (isset($data['errorMessage']) && is_string($data['errorMessage']) && trim($data['errorMessage']) !== '')
		{
			return $data['errorMessage'];
		}

		if (isset($data['error']) && is_string($data['error']) && trim($data['error']) !== '')
		{
			return $data['error'];
		}

		return null;
	}

	private static function extractOutput(array $data): mixed
	{
		if (!array_key_exists('output', $data) || $data['output'] === null)
		{
			return null;
		}

		return is_string($data['output']) || is_array($data['output'])
			? $data['output']
			: null;
	}

	private static function extractErrorCode(mixed $errorCode): int|string|null
	{
		$code = filter_var($errorCode ?? null, FILTER_VALIDATE_INT);
		if ($code !== false && $code > 0)
		{
			return $code;
		}

		if (is_string($errorCode) && preg_match('/^[a-z][a-z0-9_]*$/', $errorCode))
		{
			return $errorCode;
		}

		return null;
	}

	private static function extractSources(array $data): array
	{
		if (array_key_exists('sources', $data) && is_array($data['sources']))
		{
			return $data['sources'];
		}

		return [];
	}

	private static function extractExecutedTools(array $data): array
	{
		if (!array_key_exists('executedTools', $data))
		{
			return [];
		}

		if (is_array($data['executedTools']))
		{
			return $data['executedTools'];
		}

		self::getTracedLogger()->warning(
			'Invalid executedTools data received in Marta response',
			[
				'uuid' => $data['uuid'] ?? 'unknown',
				'executedTools' => $data['executedTools'],
			],
		);

		return [];
	}

	private static function extractFileOutput(array $data): ?array
	{
		if (!array_key_exists('fileOutput', $data))
		{
			return null;
		}
		$fileOutput = $data['fileOutput'];
		$files = is_array($fileOutput) ? ($fileOutput['files'] ?? null) : null;
		if (
			!is_array($fileOutput)
			|| !is_string($fileOutput['runId'] ?? null)
			|| preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-[1-5][a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/Di', $fileOutput['runId']) !== 1
			|| !is_string($fileOutput['batchId'] ?? null)
			|| preg_match('/^[a-f0-9]{64}$/D', $fileOutput['batchId']) !== 1
			|| !is_array($files)
			|| !array_is_list($files)
			|| count($files) < 1
			|| count($files) > FileOutputRepository::MAX_ARTIFACTS
		)
		{
			throw new ValidationException('Invalid fileOutput field');
		}
		$artifactIds = [];
		foreach ($files as $file)
		{
			$artifactId = is_array($file) ? ($file['artifactId'] ?? null) : null;
			if (
				!is_string($artifactId)
				|| preg_match('/^[a-f0-9]{64}$/D', $artifactId) !== 1
				|| isset($artifactIds[$artifactId])
				|| !is_string($file['receipt'] ?? null)
				|| $file['receipt'] === ''
			)
			{
				throw new ValidationException('Invalid fileOutput artifact');
			}
			$artifactIds[$artifactId] = true;
		}

		return $fileOutput;
	}

	private static function getTracedLogger(): TracedLogger
	{
		return ServiceLocator::getInstance()->get(TracedLogger::class);
	}
}
