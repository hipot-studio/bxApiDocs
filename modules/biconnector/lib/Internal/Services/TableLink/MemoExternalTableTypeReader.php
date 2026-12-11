<?php

namespace Bitrix\BIConnector\Internal\Services\TableLink;

use Bitrix\BIConnector\ExternalSource\Type;
use Bitrix\BIConnector\Internal\Services\RowRule\ExternalTableTypeReader;

/**
 * Keeps the source types read for the life of the instance. The types of the tables a call needs are read by one
 * query beforehand; a table missed by it is read on its own and kept as well.
 */
final class MemoExternalTableTypeReader extends ExternalTableTypeReader
{
	private readonly ExternalTableTypeReader $reader;

	/** @var array<string, string|null> Raw type by table code; null - the table is not an external dataset. */
	private array $rawTypes = [];

	public function __construct(?ExternalTableTypeReader $reader = null)
	{
		$this->reader = $reader ?? new ExternalTableTypeReader();
	}

	/**
	 * @param string[] $tableCodes
	 */
	public function preload(array $tableCodes): void
	{
		$missing = array_values(array_filter(
			array_unique(array_map('strval', $tableCodes)),
			fn(string $tableCode): bool => $tableCode !== '' && !array_key_exists($tableCode, $this->rawTypes),
		));
		if ($missing === [])
		{
			return;
		}

		$rawTypes = $this->reader->getRawTypes($missing);
		foreach ($missing as $tableCode)
		{
			$this->rawTypes[$tableCode] = $rawTypes[$tableCode] ?? null;
		}
	}

	public function getRawTypes(array $tableCodes): array
	{
		$this->preload($tableCodes);

		$rawTypes = [];
		foreach ($tableCodes as $tableCode)
		{
			$rawType = $this->rawTypes[(string)$tableCode] ?? null;
			if ($rawType !== null)
			{
				$rawTypes[(string)$tableCode] = $rawType;
			}
		}

		return $rawTypes;
	}

	public function getTypes(array $tableCodes): array
	{
		$types = [];
		foreach ($this->getRawTypes($tableCodes) as $tableCode => $rawType)
		{
			$type = Type::tryFrom($rawType);
			if ($type !== null)
			{
				$types[$tableCode] = $type;
			}
		}

		return $types;
	}

	public function getType(string $tableCode): ?Type
	{
		return $this->getTypes([$tableCode])[$tableCode] ?? null;
	}
}
