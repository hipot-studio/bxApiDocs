<?php
declare(strict_types=1);

namespace Bitrix\Disk\Internal\Service\Encryption;

/**
 * Sectors and FAT of a compound file read on demand. FAT sectors are kept once read.
 *
 * @internal
 */
final class CfbSectorReader
{
	private const MAX_REGULAR_SECTOR = 0xFFFFFFFA;

	/** @var int[] */
	private array $fatSectorIds = [];
	/** @var string[] */
	private array $fatSectors = [];

	public function __construct(private readonly ContentByteSource $source, private readonly int $sectorSize)
	{
	}

	/**
	 * @param int[] $fatSectorIds
	 */
	public function setFatSectorIds(array $fatSectorIds): void
	{
		$this->fatSectorIds = $fatSectorIds;
		$this->fatSectors = [];
	}

	/**
	 * @throws MalformedContainer The sector lies beyond the content.
	 * @throws UnreadableContent
	 */
	public function readSector(int $sectorId): string
	{
		$offset = ($sectorId + 1) * $this->sectorSize;
		$size = $this->source->getSize();
		if ($size !== null && $offset + $this->sectorSize > $size)
		{
			throw new MalformedContainer();
		}

		$bytes = $this->source->read($offset, $this->sectorSize);
		if ($bytes === null)
		{
			throw new UnreadableContent();
		}
		if (strlen($bytes) < $this->sectorSize)
		{
			throw new MalformedContainer();
		}

		return $bytes;
	}

	/**
	 * @throws MalformedContainer
	 * @throws UnreadableContent
	 */
	public function getNextSector(int $sectorId): int
	{
		$perSector = intdiv($this->sectorSize, 4);
		$index = intdiv($sectorId, $perSector);
		$fatSectorId = $this->fatSectorIds[$index] ?? null;
		if ($fatSectorId === null || $fatSectorId >= self::MAX_REGULAR_SECTOR)
		{
			throw new MalformedContainer();
		}

		$this->fatSectors[$index] ??= $this->readSector($fatSectorId);

		return unpack('V', $this->fatSectors[$index], ($sectorId % $perSector) * 4)[1];
	}
}
