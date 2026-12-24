<?php
declare(strict_types=1);

namespace Bitrix\Disk\Internal\Service\Encryption;

/**
 * Reads a local file by seeking: a container is judged without reading it whole.
 */
final class LocalPathByteSource implements ContentByteSource
{
	/** @var resource|null|false */
	private $handle = null;

	public function __construct(private readonly string $path)
	{
	}

	public function __destruct()
	{
		if (is_resource($this->handle))
		{
			fclose($this->handle);
		}
	}

	public function getSize(): ?int
	{
		$size = @filesize($this->path);

		return $size === false ? null : $size;
	}

	public function read(int $offset, int $length): ?string
	{
		if ($offset < 0 || $length < 0)
		{
			return null;
		}

		if ($this->handle === null)
		{
			$this->handle = @fopen($this->path, 'rb');
		}

		if (!is_resource($this->handle) || fseek($this->handle, $offset) !== 0)
		{
			return null;
		}

		if ($length === 0)
		{
			return '';
		}

		$bytes = '';
		while (strlen($bytes) < $length && !feof($this->handle))
		{
			$chunk = fread($this->handle, $length - strlen($bytes));
			if ($chunk === false)
			{
				return null;
			}
			if ($chunk === '')
			{
				break;
			}
			$bytes .= $chunk;
		}

		return $bytes;
	}
}
