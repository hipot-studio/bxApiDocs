<?php
declare(strict_types=1);

namespace Bitrix\Disk\Internal\Service\Encryption;

final class StringByteSource implements ContentByteSource
{
	public function __construct(private readonly string $bytes)
	{
	}

	public function getSize(): ?int
	{
		return strlen($this->bytes);
	}

	public function read(int $offset, int $length): ?string
	{
		if ($offset < 0 || $length < 0)
		{
			return null;
		}

		return (string)substr($this->bytes, $offset, $length);
	}
}
