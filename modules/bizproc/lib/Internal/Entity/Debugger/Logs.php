<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Entity\Debugger;

use Bitrix\Main\ArgumentException;
use Bitrix\Main\Type\Contract\Arrayable;
use Psr\Log\LoggerInterface;
use Psr\Log\LoggerTrait;
use Stringable;


final class Logs implements LoggerInterface, Arrayable
{
	use LoggerTrait;

	/**
	 * @var list<array<array-key, mixed>>
	 */
	private array $buffer = [];

	public static function fromArray(array $rows): self
	{
		if (!array_is_list($rows))
		{
			throw new ArgumentException('Logs must be a list of entries.', 'rows');
		}

		foreach ($rows as $row)
		{
			$timestamp = is_array($row) ? ($row['timestamp'] ?? null) : null;
			if (
				!is_array($row)
				|| !isset($row['level'], $row['message'])
				|| !array_key_exists('context', $row)
				|| !is_string($row['level'])
				|| !is_string($row['message'])
				|| ($row['context'] !== null && !is_array($row['context']))
				|| (!is_int($timestamp) && (!is_float($timestamp) || !is_finite($timestamp)))
			)
			{
				throw new ArgumentException('Invalid log entry.', 'rows');
			}
		}

		$logs = new self();
		$logs->buffer = $rows;

		return $logs;
	}

	public function toArray(): array
	{
		return $this->buffer;
	}

	/**
	 * @param mixed $level
	 * @param string|Stringable $message
	 * @param array<array-key, mixed> $context
	 */
	public function log($level, $message, array $context = []): void
	{
		$logLevel = $this->mapPsrLevel($level);
		$this->add($logLevel->value, (string)$message, $context);
	}

	private function mapPsrLevel(string $level): LogLevel
	{
		return match ($level) {
			'emergency' => LogLevel::Emergency,
			'alert' => LogLevel::Alert,
			'critical' => LogLevel::Critical,
			'error' => LogLevel::Error,
			'warning' => LogLevel::Warning,
			'info' => LogLevel::Info,
			'debug' => LogLevel::Debug,
			default => LogLevel::Notice,
		};
	}

	private function add(string $level, string $message, array|null $context = null, float|null $timestamp = null): void
	{
		$this->buffer[] = [
			'level' => $level,
			'message' => $message,
			'context' => $context ?? null,
			'timestamp' => $timestamp ?? Timestamp::now()->getValue(),
		];
	}
}
