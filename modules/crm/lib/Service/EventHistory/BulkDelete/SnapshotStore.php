<?php

namespace Bitrix\Crm\Service\EventHistory\BulkDelete;

final class SnapshotStore
{
	public const LIFETIME = 86400;

	private const MAX_READ_SIZE = 500;
	private const MAX_CHECKPOINT_SIZE = 1048576;
	private const FILE_NAME = 'ids';
	private const CHECKPOINT_PREFIX = 'step-';
	private const EXPIRATION_PREFIX_LENGTH = 8;

	private \Closure $directoryResolver;
	private \Closure $clock;

	public function __construct(?\Closure $directoryResolver = null, ?\Closure $clock = null)
	{
		$this->directoryResolver = $directoryResolver ?? static function (string $ref): string {
			$expiresAt = hexdec(substr($ref, 0, self::EXPIRATION_PREFIX_LENGTH));

			return \CTempFile::GetAbsoluteRoot()
				. '/BXTEMP-' . date('Y-m-d/H/', $expiresAt)
				. 'crm/history-bulk-delete/' . $ref
			;
		};
		$this->clock = $clock ?? static fn(): int => time();
	}

	public function create(): string
	{
		do
		{
			$expiresAt = ($this->clock)() + self::LIFETIME;
			if ($expiresAt <= 0 || $expiresAt > 0xffffffff)
			{
				throw new \RuntimeException('OPERATION_FAILED');
			}
			$ref = sprintf('%08x', $expiresAt) . bin2hex(random_bytes(28));
			$directory = $this->directory($ref);
		}
		while (is_dir($directory));

		if (!mkdir($directory, 0700, true) && !is_dir($directory))
		{
			throw new \RuntimeException('OPERATION_FAILED');
		}
		$handle = fopen($this->path($ref), 'x+b');
		if ($handle === false)
		{
			@rmdir($directory);
			throw new \RuntimeException('OPERATION_FAILED');
		}
		fclose($handle);

		return $ref;
	}

	public static function getExpiresAt(string $ref): ?int
	{
		if (preg_match('/^[a-f0-9]{64}$/D', $ref) !== 1)
		{
			return null;
		}

		return hexdec(substr($ref, 0, self::EXPIRATION_PREFIX_LENGTH));
	}

	public function append(string $ref, array $ids): void
	{
		$this->validateRef($ref);
		$this->validateIds($ids);
		if ($ids === [])
		{
			return;
		}
		$handle = fopen($this->path($ref), 'ab');
		if ($handle === false)
		{
			throw new \RuntimeException('CONTEXT_EXPIRED');
		}
		try
		{
			if (!flock($handle, LOCK_EX))
			{
				throw new \RuntimeException('OPERATION_FAILED');
			}
			$data = implode("\n", $ids) . "\n";
			if (fwrite($handle, $data) !== strlen($data) || !fflush($handle))
			{
				throw new \RuntimeException('OPERATION_FAILED');
			}
		}
		finally
		{
			flock($handle, LOCK_UN);
			fclose($handle);
		}
	}

	public function appendAt(string $ref, int $offset, array $ids): int
	{
		$this->validateRef($ref);
		$this->validateIds($ids);
		if ($offset < 0)
		{
			throw new \RuntimeException('INVALID_CONTEXT');
		}
		$handle = fopen($this->path($ref), 'c+b');
		if ($handle === false)
		{
			throw new \RuntimeException('CONTEXT_EXPIRED');
		}
		try
		{
			if (!flock($handle, LOCK_EX))
			{
				throw new \RuntimeException('OPERATION_FAILED');
			}
			$stat = fstat($handle);
			if (!is_array($stat) || $offset > $stat['size'] || !ftruncate($handle, $offset))
			{
				throw new \RuntimeException('INVALID_CONTEXT');
			}
			if (fseek($handle, $offset) !== 0)
			{
				throw new \RuntimeException('OPERATION_FAILED');
			}
			if ($ids !== [])
			{
				$data = implode("\n", $ids) . "\n";
				if (fwrite($handle, $data) !== strlen($data) || !fflush($handle))
				{
					throw new \RuntimeException('OPERATION_FAILED');
				}
			}
			$nextOffset = ftell($handle);
			if ($nextOffset === false)
			{
				throw new \RuntimeException('OPERATION_FAILED');
			}

			return $nextOffset;
		}
		finally
		{
			flock($handle, LOCK_UN);
			fclose($handle);
		}
	}

	public function read(string $ref, int $offset, int $limit): array
	{
		$this->validateRef($ref);
		if ($offset < 0 || $limit <= 0 || $limit > self::MAX_READ_SIZE)
		{
			throw new \RuntimeException('INVALID_CONTEXT');
		}
		$handle = fopen($this->path($ref), 'rb');
		if ($handle === false)
		{
			throw new \RuntimeException('CONTEXT_EXPIRED');
		}
		try
		{
			if (fseek($handle, $offset) !== 0)
			{
				throw new \RuntimeException('INVALID_CONTEXT');
			}
			$ids = [];
			while (count($ids) < $limit && ($line = fgets($handle)) !== false)
			{
				$value = rtrim($line, "\r\n");
				if (preg_match('/^[1-9][0-9]*$/D', $value) !== 1 || (string)(int)$value !== $value)
				{
					throw new \RuntimeException('INVALID_CONTEXT');
				}
				$ids[] = (int)$value;
			}
			$nextOffset = ftell($handle);
			if ($nextOffset === false)
			{
				throw new \RuntimeException('OPERATION_FAILED');
			}

			return ['ids' => $ids, 'offset' => $nextOffset];
		}
		finally
		{
			fclose($handle);
		}
	}

	public function writeStepCheckpoint(string $ref, string $stepRef, string $state, array $payload): void
	{
		$this->validateRef($ref);
		$this->validateStepRef($stepRef);
		if (!in_array($state, ['pending', 'completed'], true))
		{
			throw new \RuntimeException('INVALID_CONTEXT');
		}
		$data = serialize(['state' => $state, 'payload' => $payload]);
		if (strlen($data) > self::MAX_CHECKPOINT_SIZE)
		{
			throw new \RuntimeException('OPERATION_FAILED');
		}
		$path = $this->checkpointPath($ref, $stepRef, $state);
		$temporaryPath = $path . '.' . bin2hex(random_bytes(8));
		$handle = fopen($temporaryPath, 'x+b');
		if ($handle === false)
		{
			throw new \RuntimeException('OPERATION_FAILED');
		}
		try
		{
			if (!flock($handle, LOCK_EX) || fwrite($handle, $data) !== strlen($data) || !fflush($handle))
			{
				throw new \RuntimeException('OPERATION_FAILED');
			}
		}
		finally
		{
			flock($handle, LOCK_UN);
			fclose($handle);
		}
		if (!rename($temporaryPath, $path))
		{
			@unlink($temporaryPath);
			throw new \RuntimeException('OPERATION_FAILED');
		}
	}

	public function readStepCheckpoint(string $ref, string $stepRef): ?array
	{
		$this->validateRef($ref);
		$this->validateStepRef($stepRef);
		foreach (['completed', 'pending'] as $state)
		{
			$path = $this->checkpointPath($ref, $stepRef, $state);
			if (!is_file($path))
			{
				continue;
			}
			$data = file_get_contents($path, false, null, 0, self::MAX_CHECKPOINT_SIZE + 1);
			if ($data === false || strlen($data) > self::MAX_CHECKPOINT_SIZE)
			{
				throw new \RuntimeException('OPERATION_FAILED');
			}
			$checkpoint = unserialize($data, ['allowed_classes' => false]);
			if (
				!is_array($checkpoint)
				|| ($checkpoint['state'] ?? null) !== $state
				|| !is_array($checkpoint['payload'] ?? null)
			)
			{
				throw new \RuntimeException('OPERATION_FAILED');
			}

			return $checkpoint;
		}

		return null;
	}

	public function deleteStepCheckpoint(string $ref, string $stepRef): void
	{
		if (preg_match('/^[a-f0-9]{64}$/D', $ref) !== 1 || preg_match('/^[a-f0-9]{64}$/D', $stepRef) !== 1)
		{
			return;
		}
		@unlink($this->checkpointPath($ref, $stepRef, 'pending'));
		@unlink($this->checkpointPath($ref, $stepRef, 'completed'));
	}

	public function delete(string $ref): void
	{
		if (preg_match('/^[a-f0-9]{64}$/D', $ref) !== 1)
		{
			return;
		}
		$directory = $this->directory($ref);
		@unlink($this->path($ref));
		foreach (@scandir($directory) ?: [] as $fileName)
		{
			$pattern = '/^' . self::CHECKPOINT_PREFIX
				. '(?:pending|completed)-[a-f0-9]{64}(?:\.[a-f0-9]{16})?$/D'
			;
			if (preg_match($pattern, $fileName) === 1)
			{
				@unlink($directory . $fileName);
			}
		}
		@rmdir($directory);
	}

	private function path(string $ref): string
	{
		return $this->directory($ref) . self::FILE_NAME;
	}

	private function directory(string $ref): string
	{
		return rtrim(($this->directoryResolver)($ref), '/\\') . '/';
	}

	private function checkpointPath(string $ref, string $stepRef, string $state): string
	{
		return $this->directory($ref) . self::CHECKPOINT_PREFIX . $state . '-' . $stepRef;
	}

	private function validateRef(string $ref): void
	{
		if (preg_match('/^[a-f0-9]{64}$/D', $ref) !== 1)
		{
			throw new \RuntimeException('INVALID_CONTEXT');
		}
	}

	private function validateStepRef(string $stepRef): void
	{
		if (preg_match('/^[a-f0-9]{64}$/D', $stepRef) !== 1)
		{
			throw new \RuntimeException('INVALID_CONTEXT');
		}
	}

	private function validateIds(array $ids): void
	{
		$previous = 0;
		foreach ($ids as $id)
		{
			if (!is_int($id) || $id <= $previous)
			{
				throw new \RuntimeException('INVALID_CONTEXT');
			}
			$previous = $id;
		}
	}
}
