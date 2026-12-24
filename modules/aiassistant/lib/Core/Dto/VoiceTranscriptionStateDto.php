<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Dto;

use Bitrix\AiAssistant\Analytics\Voice\VoiceAnalyticsContext;

final class VoiceTranscriptionStateDto
{
	public const PARAM_NAME = 'voiceTranscriptionState';
	public const MARKER_PARAM_NAME = 'voiceAgentTurnContextId';
	public const VERSION = 1;

	public const PHASE_TRANSCRIBING = 'transcribing';
	public const PHASE_DISPATCHING = 'dispatching';
	public const PHASE_MARTA = 'marta';
	public const PHASE_FAILED = 'failed';
	public const PHASE_STOPPED = 'stopped';

	public const FILE_STARTING = 'starting';
	public const FILE_OWNED = 'owned';
	public const FILE_SHARED = 'shared';
	public const FILE_COMPLETED = 'completed';

	/**
	 * @param array<int, array{
	 *     fileId: int,
	 *     diskFileId: int,
	 *     launchState: string,
	 *     ownerMessageId: ?int,
	 *     deferredFailureMessageIds: int[]
	 * }> $files
	 */
	private function __construct(
		public readonly string $contextId,
		public readonly string $phase,
		private readonly array $files,
		public readonly ?VoiceAnalyticsContext $analyticsContext = null,
	)
	{
	}

	public static function create(string $contextId, array $attachments): ?self
	{
		if ($contextId === '')
		{
			return null;
		}

		$files = [];
		foreach ($attachments as $attachment)
		{
			$fileId = (int)($attachment['source_file_id'] ?? 0);
			$diskFileId = (int)($attachment['disk_file_id'] ?? 0);
			if ($fileId <= 0 || $diskFileId <= 0 || isset($files[$fileId]))
			{
				return null;
			}

			$files[$fileId] = [
				'fileId' => $fileId,
				'diskFileId' => $diskFileId,
				'launchState' => self::FILE_STARTING,
				'ownerMessageId' => null,
				'deferredFailureMessageIds' => [],
				'deferredEmptyMessageIds' => [],
			];
		}

		return $files === [] ? null : new self($contextId, self::PHASE_TRANSCRIBING, $files);
	}

	public static function fromArray(mixed $value): ?self
	{
		if (!is_array($value) || (int)($value['version'] ?? 0) !== self::VERSION)
		{
			return null;
		}

		$contextId = $value['contextId'] ?? null;
		$phase = $value['phase'] ?? null;
		$rawFiles = $value['files'] ?? null;
		if (
			!is_string($contextId)
			|| $contextId === ''
			|| !is_string($phase)
			|| !in_array($phase, self::getPhases(), true)
			|| !is_array($rawFiles)
			|| !array_is_list($rawFiles)
			|| $rawFiles === []
		)
		{
			return null;
		}

		$files = [];
		foreach ($rawFiles as $rawFile)
		{
			if (!is_array($rawFile))
			{
				return null;
			}

			$fileId = (int)($rawFile['fileId'] ?? 0);
			$diskFileId = (int)($rawFile['diskFileId'] ?? 0);
			$launchState = $rawFile['launchState'] ?? null;
			$ownerMessageId = $rawFile['ownerMessageId'] ?? null;
			$deferredFailureMessageIds = $rawFile['deferredFailureMessageIds'] ?? null;
			$deferredEmptyMessageIds = $rawFile['deferredEmptyMessageIds'] ?? [];
			if (
				$fileId <= 0
				|| $diskFileId <= 0
				|| isset($files[$fileId])
				|| !is_string($launchState)
				|| !in_array($launchState, self::getFileStates(), true)
				|| ($ownerMessageId !== null && (!is_int($ownerMessageId) || $ownerMessageId <= 0))
				|| !is_array($deferredFailureMessageIds)
				|| !array_is_list($deferredFailureMessageIds)
				|| !is_array($deferredEmptyMessageIds)
				|| !array_is_list($deferredEmptyMessageIds)
			)
			{
				return null;
			}

			$failures = [];
			foreach ($deferredFailureMessageIds as $messageId)
			{
				if (!is_int($messageId) || $messageId <= 0)
				{
					return null;
				}

				$failures[$messageId] = $messageId;
			}

			if (
				($launchState === self::FILE_OWNED) !== ($ownerMessageId !== null)
				|| in_array($launchState, [self::FILE_STARTING, self::FILE_COMPLETED], true)
					&& $ownerMessageId !== null
			)
			{
				return null;
			}

			$files[$fileId] = [
				'fileId' => $fileId,
				'diskFileId' => $diskFileId,
				'launchState' => $launchState,
				'ownerMessageId' => $ownerMessageId,
				'deferredFailureMessageIds' => array_values($failures),
				'deferredEmptyMessageIds' => array_values(array_intersect($deferredEmptyMessageIds, $failures)),
			];
		}

		$context = VoiceAnalyticsContext::fromArray($value['analyticsContext'] ?? null);

		return new self($contextId, $phase, $files, $context?->contextId === $contextId ? $context : null);
	}

	public function toArray(): array
	{
		return [
			'version' => self::VERSION,
			'contextId' => $this->contextId,
			'phase' => $this->phase,
			'files' => array_values($this->files),
			...($this->analyticsContext === null ? [] : ['analyticsContext' => $this->analyticsContext->toArray()]),
		];
	}

	public function withAnalyticsContext(VoiceAnalyticsContext $context): ?self
	{
		return $context->contextId === $this->contextId
			? new self($this->contextId, $this->phase, $this->files, $context)
			: null;
	}

	public function getFiles(): array
	{
		return array_values($this->files);
	}

	public function getFile(int $fileId): ?array
	{
		return $this->files[$fileId] ?? null;
	}

	public function withPhase(string $phase): ?self
	{
		if (!in_array($phase, self::getPhases(), true))
		{
			return null;
		}

		return new self($this->contextId, $phase, $this->files, $this->analyticsContext);
	}

	public function withLaunchState(int $fileId, string $launchState, ?int $ownerMessageId = null): ?self
	{
		if (
			!isset($this->files[$fileId])
			|| !in_array($launchState, self::getFileStates(), true)
			|| ($launchState === self::FILE_OWNED) !== ($ownerMessageId !== null && $ownerMessageId > 0)
		)
		{
			return null;
		}

		$files = $this->files;
		$files[$fileId]['launchState'] = $launchState;
		$files[$fileId]['ownerMessageId'] = $ownerMessageId;
		if ($launchState === self::FILE_COMPLETED)
		{
			$files[$fileId]['deferredFailureMessageIds'] = [];
			$files[$fileId]['deferredEmptyMessageIds'] = [];
		}

		return new self($this->contextId, $this->phase, $files, $this->analyticsContext);
	}

	public function withDeferredFailure(int $fileId, int $messageId, bool $successful = false): ?self
	{
		if (!isset($this->files[$fileId]) || $messageId <= 0)
		{
			return null;
		}

		$files = $this->files;
		$failures = $files[$fileId]['deferredFailureMessageIds'];
		if (!in_array($messageId, $failures, true))
		{
			$failures[] = $messageId;
		}
		$files[$fileId]['deferredFailureMessageIds'] = $failures;
		if ($successful && !in_array($messageId, $files[$fileId]['deferredEmptyMessageIds'], true))
		{
			$files[$fileId]['deferredEmptyMessageIds'][] = $messageId;
		}

		return new self($this->contextId, $this->phase, $files, $this->analyticsContext);
	}

	public function allFilesCompleted(): bool
	{
		foreach ($this->files as $file)
		{
			if ($file['launchState'] !== self::FILE_COMPLETED)
			{
				return false;
			}
		}

		return true;
	}

	private static function getPhases(): array
	{
		return [
			self::PHASE_TRANSCRIBING, self::PHASE_DISPATCHING, self::PHASE_MARTA, self::PHASE_FAILED, self::PHASE_STOPPED,
		];
	}

	private static function getFileStates(): array
	{
		return [self::FILE_STARTING, self::FILE_OWNED, self::FILE_SHARED, self::FILE_COMPLETED];
	}
}
