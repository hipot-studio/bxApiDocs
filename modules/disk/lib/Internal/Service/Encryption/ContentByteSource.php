<?php
declare(strict_types=1);

namespace Bitrix\Disk\Internal\Service\Encryption;

/**
 * Random access to the bytes of a content. Null from a method means the content could not be read.
 */
interface ContentByteSource
{
	public function getSize(): ?int;

	public function read(int $offset, int $length): ?string;
}
