<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Duplicate;

/** Counts serialized values without allocating their PHP arrays. */
final class SerializedValueCounter
{
	private int $offset = 0;
	private int $count = 0;

	public function count(string $raw, int $limit): int
	{
		$this->offset = 0;
		$this->count = 0;
		$this->scan($raw, $limit, 0);
		if ($this->offset !== strlen($raw))
		{
			throw new CompareLimitExceededException();
		}

		return $this->count;
	}

	private function scan(string $raw, int $limit, int $depth): void
	{
		if (++$this->count > $limit || $depth > 64 || $this->offset >= strlen($raw))
		{
			throw new CompareLimitExceededException();
		}
		$type = $raw[$this->offset++];
		if ($type === 'N' && substr($raw, $this->offset++, 1) === ';')
		{
			return;
		}
		if (substr($raw, $this->offset++, 1) !== ':')
		{
			throw new CompareLimitExceededException();
		}
		if (in_array($type, ['b', 'i', 'd'], true))
		{
			$end = strpos($raw, ';', $this->offset);
			if ($end === false || $end - $this->offset > 32)
			{
				throw new CompareLimitExceededException();
			}
			$this->offset = $end + 1;

			return;
		}
		$end = strpos($raw, ':', $this->offset);
		if ($end === false || $end - $this->offset > 10)
		{
			throw new CompareLimitExceededException();
		}
		$size = substr($raw, $this->offset, $end - $this->offset);
		if (preg_match('/^[0-9]+$/D', $size) !== 1)
		{
			throw new CompareLimitExceededException();
		}
		$this->offset = $end + 1;
		if ($type === 's')
		{
			if (substr($raw, $this->offset, 1) !== '"')
			{
				throw new CompareLimitExceededException();
			}
			$this->offset += (int)$size + 1;
			if (substr($raw, $this->offset, 2) !== '";')
			{
				throw new CompareLimitExceededException();
			}
			$this->offset += 2;

			return;
		}
		if ($type !== 'a' || substr($raw, $this->offset++, 1) !== '{')
		{
			throw new CompareLimitExceededException();
		}
		for ($index = 0; $index < (int)$size; ++$index)
		{
			$this->scan($raw, $limit, $depth + 1);
			$this->scan($raw, $limit, $depth + 1);
		}
		if (substr($raw, $this->offset++, 1) !== '}')
		{
			throw new CompareLimitExceededException();
		}
	}
}
