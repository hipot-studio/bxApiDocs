<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Analytics\Voice;

final class VoiceAnalyticsContext
{
	public const PARAM_NAME = 'voiceAnalyticsContext';
	public const VERSION = 1;
	public const MAX_FILES = 100;
	private const MAX_LABEL_LENGTH = 128;
	private const FINISH_STATUSES = [
		'success', 'error_start', 'error_unsupported', 'error_file', 'error_limit_baas',
		'error_provider', 'error_empty', 'error_b24', 'error_timeout',
	];
	private const PROPERTY_KEYS = [
		'provider', 'web_search', 'agent_mode', 'role_mode', 'role', 'reasoning',
		'chat_type', 'mcp', 'mcp_count', 'mcp_server', 'origin', 'requestSource',
	];

	private function __construct(
		public readonly string $contextId,
		public readonly int $messageId,
		public readonly int $chatId,
		public readonly int $userId,
		public readonly int $startedAtMs,
		public readonly string $provider,
		public readonly array $chatAnalytics,
		private readonly array $files,
		private readonly bool $startClaimed,
		private readonly ?array $terminal,
	)
	{
	}

	/** Creates a content-free snapshot for the original source message. */
	public static function create(array $snapshot, array $fileIds): ?self
	{
		$snapshot['version'] = self::VERSION;
		$snapshot['startClaimed'] = false;
		$snapshot['terminal'] = null;
		$snapshot['files'] = array_map(static fn($fileId) => [
			'fileId' => $fileId,
			'launchKind' => null,
			'lateClaimed' => false,
			'resultConsumed' => false,
		], $fileIds);

		return self::fromArray($snapshot);
	}

	public static function fromArray(mixed $value): ?self
	{
		if (!is_array($value) || ($value['version'] ?? null) !== self::VERSION)
		{
			return null;
		}
		foreach (['messageId', 'chatId', 'userId', 'startedAtMs'] as $key)
		{
			if (!is_int($value[$key] ?? null) || $value[$key] <= 0)
			{
				return null;
			}
		}
		if (
			!self::isLabel($value['contextId'] ?? null)
			|| ($value['contextId'] ?? '') === ''
			|| !self::isLabel($value['provider'] ?? null)
			|| !is_bool($value['startClaimed'] ?? null)
			|| !is_array($value['files'] ?? null)
			|| !array_is_list($value['files'])
			|| count($value['files']) < 1
			|| count($value['files']) > self::MAX_FILES
		)
		{
			return null;
		}
		$analytics = self::normalizeChatAnalytics($value['chatAnalytics'] ?? null, $value['chatId'], $value['userId']);
		if ($analytics === null)
		{
			return null;
		}
		$files = [];
		foreach ($value['files'] as $file)
		{
			if (
				!is_array($file)
				|| !is_int($file['fileId'] ?? null)
				|| $file['fileId'] <= 0
				|| isset($files[$file['fileId']])
				|| !in_array($file['launchKind'] ?? null, [null, 'ready', 'new_job', 'shared_job'], true)
				|| !is_bool($file['lateClaimed'] ?? null)
				|| !is_bool($file['resultConsumed'] ?? false)
			)
			{
				return null;
			}
			$files[$file['fileId']] = [
				'fileId' => $file['fileId'],
				'launchKind' => $file['launchKind'] ?? null,
				'lateClaimed' => $file['lateClaimed'],
				'resultConsumed' => $file['resultConsumed'] ?? false,
			];
		}
		$terminal = $value['terminal'] ?? null;
		if ($terminal !== null && (
			!is_array($terminal)
			|| !$value['startClaimed']
			|| !self::isTerminal($terminal['event'] ?? null, $terminal['status'] ?? null)
			|| !is_int($terminal['atMs'] ?? null)
			|| $terminal['atMs'] < $value['startedAtMs']
		))
		{
			return null;
		}
		if ($terminal === null && in_array(true, array_column($files, 'lateClaimed'), true))
		{
			return null;
		}

		return new self(
			$value['contextId'], $value['messageId'], $value['chatId'], $value['userId'],
			$value['startedAtMs'], $value['provider'] === '' ? 'unknown' : $value['provider'], $analytics,
			$files, $value['startClaimed'],
			$terminal === null ? null : array_intersect_key($terminal, array_flip(['event', 'status', 'atMs'])),
		);
	}

	public function toArray(): array
	{
		return [
			'version' => self::VERSION,
			'contextId' => $this->contextId,
			'messageId' => $this->messageId,
			'chatId' => $this->chatId,
			'userId' => $this->userId,
			'startedAtMs' => $this->startedAtMs,
			'provider' => $this->provider,
			'chatAnalytics' => $this->chatAnalytics,
			'files' => array_values($this->files),
			'startClaimed' => $this->startClaimed,
			'terminal' => $this->terminal,
		];
	}

	public function withLaunchKind(int $fileId, string $kind): ?self
	{
		$file = $this->files[$fileId] ?? null;
		if (
			$this->terminal !== null
			|| $file === null
			|| !in_array($kind, ['ready', 'new_job', 'shared_job'], true)
			|| ($file['launchKind'] !== null && $file['launchKind'] !== $kind)
		)
		{
			return null;
		}
		$data = $this->toArray();
		$files = $this->files;
		$files[$fileId]['launchKind'] = $kind;
		$data['files'] = array_values($files);

		return self::fromArray($data);
	}

	public function withStartClaimed(): ?self
	{
		if ($this->startClaimed)
		{
			return null;
		}
		$data = $this->toArray();
		$data['startClaimed'] = true;

		return self::fromArray($data);
	}

	public function withTerminal(string $event, string $status, int $atMs): ?self
	{
		if ($this->terminal !== null)
		{
			return null;
		}
		$data = $this->toArray();
		$data['terminal'] = ['event' => $event, 'status' => $status, 'atMs' => $atMs];

		return self::fromArray($data);
	}

	public function withResultConsumed(int $fileId): ?self
	{
		if ($this->terminal !== null || !isset($this->files[$fileId]) || $this->files[$fileId]['resultConsumed'])
		{
			return null;
		}
		$data = $this->toArray();
		$files = $this->files;
		$files[$fileId]['resultConsumed'] = true;
		$data['files'] = array_values($files);

		return self::fromArray($data);
	}

	public function getFile(int $fileId): ?array
	{
		return $this->files[$fileId] ?? null;
	}

	public function withLateFileClaimed(int $fileId): ?self
	{
		if ($this->terminal === null || !isset($this->files[$fileId]) || $this->files[$fileId]['lateClaimed']
			|| $this->files[$fileId]['resultConsumed'])
		{
			return null;
		}
		$data = $this->toArray();
		$files = $this->files;
		$files[$fileId]['lateClaimed'] = true;
		$data['files'] = array_values($files);

		return self::fromArray($data);
	}

	public function getLaunchType(): string
	{
		$kinds = array_unique(array_filter(array_column($this->files, 'launchKind')));

		return count($kinds) > 1 ? 'mixed' : (array_values($kinds)[0] ?? '');
	}

	public function getFilesCount(): int
	{
		return count($this->files);
	}

	public function getTerminal(): ?array
	{
		return $this->terminal;
	}

	public function getTranscribeMs(): ?int
	{
		return $this->terminal === null ? null : $this->terminal['atMs'] - $this->startedAtMs;
	}

	private static function isTerminal(mixed $event, mixed $status): bool
	{
		return ($event === 'finish_transcript' && in_array($status, self::FINISH_STATUSES, true))
			|| ($event === 'cancel_transcript' && $status === '');
	}

	private static function isLabel(mixed $value): bool
	{
		return is_string($value)
			&& strlen($value) <= self::MAX_LABEL_LENGTH
			&& preg_match('/^[a-zA-Z0-9_.-]*$/D', $value) === 1;
	}

	private static function normalizeChatAnalytics(mixed $value, int $chatId, int $userId): ?array
	{
		if (
			!is_array($value)
			|| ($value['chatId'] ?? null) !== $chatId
			|| ($value['userId'] ?? null) !== $userId
			|| !in_array($value['chatType'] ?? null, ['private', 'multiuser'], true)
			|| !is_array($value['properties'] ?? null)
		)
		{
			return null;
		}
		$properties = array_intersect_key($value['properties'], array_flip(self::PROPERTY_KEYS));
		foreach (array_slice(self::PROPERTY_KEYS, 0, 9) as $key)
		{
			if (!array_key_exists($key, $properties))
			{
				return null;
			}
		}
		foreach (['web_search', 'agent_mode', 'role_mode', 'reasoning', 'mcp'] as $key)
		{
			if (!in_array($properties[$key], ['on', 'off'], true))
			{
				return null;
			}
		}
		if (
			!in_array($properties['chat_type'], ['general', 'right'], true)
			|| (($properties['mcp'] === 'on') !== ($properties['mcp_count'] > 0))
		)
		{
			return null;
		}
		foreach ($properties as $key => $property)
		{
			if ($key === 'mcp_count' ? (!is_int($property) || $property < 0) : !self::isLabel($property))
			{
				return null;
			}
		}
		$result = [
			'chatId' => $chatId,
			'userId' => $userId,
			'chatType' => $value['chatType'],
			'properties' => $properties,
		];
		foreach (['section', 'subSection'] as $key)
		{
			if (array_key_exists($key, $value))
			{
				if (!self::isLabel($value[$key]))
				{
					return null;
				}
				$result[$key] = $value[$key];
			}
		}

		return $result;
	}
}
