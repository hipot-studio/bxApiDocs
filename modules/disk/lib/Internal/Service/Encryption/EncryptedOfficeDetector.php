<?php
declare(strict_types=1);

namespace Bitrix\Disk\Internal\Service\Encryption;

use Bitrix\Disk\Public\Enum\ContentEncryptionState;

/**
 * Tells an OOXML document encrypted with a password from any other content without the password.
 * An encrypted OOXML is a compound file (CFB, [MS-CFB]) whose directory holds the streams EncryptionInfo
 * and EncryptedPackage ([MS-OFFCRYPTO] 2.3.4). Any other content is plain, a malformed container too.
 *
 * Only the head is read for content that is not a compound file; for a compound file the header,
 * the FAT sectors on the directory chain and the directory itself are read, wherever they lie.
 */
final class EncryptedOfficeDetector
{
	public const CANDIDATE_EXTENSIONS = [
		'docx', 'docm', 'dotx', 'dotm',
		'xlsx', 'xlsm', 'xltx', 'xltm', 'xlsb',
		'pptx', 'pptm', 'potx', 'potm', 'ppsx', 'ppsm',
	];

	private const SIGNATURE = "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1";
	private const HEADER_LENGTH = 512;
	private const HEADER_DIFAT_COUNT = 109;
	private const DIRECTORY_ENTRY_LENGTH = 128;
	private const ENTRY_TYPE_STREAM = 2;
	private const ENTRY_TYPE_ROOT = 5;
	// Sector ids from MAXREGSECT up are markers (end of chain, free, FAT, DIFAT), not sectors.
	private const MAX_REGULAR_SECTOR = 0xFFFFFFFA;
	private const MAX_DIRECTORY_SECTORS = 1024;
	private const MAX_FAT_SECTORS = 65536;
	// A longer chain of the package is followed this far only: 128 MB in sectors of 512 bytes.
	private const MAX_STREAM_SECTORS = 262144;

	private const STREAM_ENCRYPTION_INFO = 'EncryptionInfo';
	private const STREAM_ENCRYPTED_PACKAGE = 'EncryptedPackage';

	public function __construct(private readonly int $maxStreamSectors = self::MAX_STREAM_SECTORS)
	{
	}

	public static function isCandidateName(string $name): bool
	{
		$dot = strrpos($name, '.');
		if ($dot === false)
		{
			return false;
		}

		return in_array(strtolower(substr($name, $dot + 1)), self::CANDIDATE_EXTENSIONS, true);
	}

	public static function isCfbHead(string $head): bool
	{
		return strlen($head) >= strlen(self::SIGNATURE) && strncmp($head, self::SIGNATURE, strlen(self::SIGNATURE)) === 0;
	}

	/**
	 * @param ContentByteSource $source Bytes of the content.
	 * @param string|null $knownHead Leading bytes already read by the caller: a head that is not a compound file
	 * settles the answer without reads.
	 * @return ContentEncryptionState|null Null when the content could not be read.
	 */
	public function detect(ContentByteSource $source, ?string $knownHead = null): ?ContentEncryptionState
	{
		if ($knownHead !== null && strlen($knownHead) >= strlen(self::SIGNATURE) && !self::isCfbHead($knownHead))
		{
			return ContentEncryptionState::Plain;
		}

		try
		{
			$header = ($knownHead !== null && strlen($knownHead) >= self::HEADER_LENGTH)
				? substr($knownHead, 0, self::HEADER_LENGTH)
				: $source->read(0, self::HEADER_LENGTH)
			;
			if ($header === null)
			{
				return null;
			}

			if (!self::isCfbHead($header) || strlen($header) < self::HEADER_LENGTH)
			{
				return ContentEncryptionState::Plain;
			}

			return $this->detectInContainer($source, $header);
		}
		catch (MalformedContainer)
		{
			return ContentEncryptionState::Plain;
		}
		catch (UnreadableContent)
		{
			return null;
		}
	}

	private function detectInContainer(ContentByteSource $source, string $header): ContentEncryptionState
	{
		$sectorShift = $this->readUint16($header, 30);
		if ($sectorShift !== 9 && $sectorShift !== 12)
		{
			throw new MalformedContainer();
		}
		$sectorSize = 1 << $sectorShift;

		$container = new CfbSectorReader($source, $sectorSize);

		$container->setFatSectorIds($this->readFatSectorIds($container, $header, $sectorSize));

		$foundInfo = false;
		$package = null;
		$root = null;
		$visited = [];
		$sectorId = $this->readUint32($header, 48);
		while ($sectorId < self::MAX_REGULAR_SECTOR)
		{
			if (isset($visited[$sectorId]) || count($visited) >= self::MAX_DIRECTORY_SECTORS)
			{
				throw new MalformedContainer();
			}
			$visited[$sectorId] = true;

			$sector = $container->readSector($sectorId);
			for ($offset = 0; $offset < $sectorSize; $offset += self::DIRECTORY_ENTRY_LENGTH)
			{
				$entry = substr($sector, $offset, self::DIRECTORY_ENTRY_LENGTH);
				if (
					$root === null
					&& strlen($entry) === self::DIRECTORY_ENTRY_LENGTH
					&& ord($entry[66]) === self::ENTRY_TYPE_ROOT
				)
				{
					$root = $entry;
				}
				$name = $this->readStreamName($entry);
				$foundInfo = $foundInfo || $name === self::STREAM_ENCRYPTION_INFO;
				if ($package === null && $name === self::STREAM_ENCRYPTED_PACKAGE)
				{
					$package = $entry;
				}
			}

			if ($foundInfo && $package !== null)
			{
				$this->assertStreamDataPresent($container, $source, $header, $package, $root, $sectorSize);

				return ContentEncryptionState::Encrypted;
			}

			$sectorId = $container->getNextSector($sectorId);
		}

		return ContentEncryptionState::Plain;
	}

	/**
	 * A container cut after its directory still names both streams: the package is encrypted only when its
	 * data is there. A package below the cutoff lies in the mini stream, the data of the root entry. The chain
	 * of that data is followed over its whole length, and its farthest sector is read.
	 *
	 * @throws MalformedContainer
	 * @throws UnreadableContent
	 */
	private function assertStreamDataPresent(
		CfbSectorReader $container,
		ContentByteSource $source,
		string $header,
		string $package,
		?string $root,
		int $sectorSize,
	): void
	{
		$entry = $this->readUint32($package, 120) < $this->readUint32($header, 56) ? $root : $package;
		if ($entry === null)
		{
			throw new MalformedContainer();
		}

		$sectorId = $this->readUint32($entry, 116);
		if ($sectorId >= self::MAX_REGULAR_SECTOR)
		{
			throw new MalformedContainer();
		}

		$streamSectors = max(1, intdiv($this->readUint32($entry, 120) + $sectorSize - 1, $sectorSize));
		// Past the followed part of a long chain the length still counts: the content holds every sector of it.
		$size = $source->getSize();
		if ($size !== null && $size < (1 + $streamSectors) * $sectorSize)
		{
			throw new MalformedContainer();
		}

		$sectorCount = min($streamSectors, $this->maxStreamSectors);
		$farthestSectorId = $sectorId;
		for ($i = 1; $i < $sectorCount; $i++)
		{
			$sectorId = $container->getNextSector($sectorId);
			if ($sectorId >= self::MAX_REGULAR_SECTOR)
			{
				throw new MalformedContainer();
			}
			$farthestSectorId = max($farthestSectorId, $sectorId);
		}

		$container->readSector($farthestSectorId);
	}

	/**
	 * Ids of the FAT sectors: the first 109 lie in the header, the rest in the DIFAT chain.
	 *
	 * @return int[]
	 */
	private function readFatSectorIds(CfbSectorReader $container, string $header, int $sectorSize): array
	{
		$fatSectorCount = $this->readUint32($header, 44);
		if ($fatSectorCount > self::MAX_FAT_SECTORS)
		{
			throw new MalformedContainer();
		}

		$ids = [];
		for ($i = 0; $i < min($fatSectorCount, self::HEADER_DIFAT_COUNT); $i++)
		{
			$ids[] = $this->readUint32($header, 76 + $i * 4);
		}

		$difatSectorId = $this->readUint32($header, 68);
		$perSector = intdiv($sectorSize, 4) - 1;
		$visited = [];
		while (count($ids) < $fatSectorCount && $difatSectorId < self::MAX_REGULAR_SECTOR)
		{
			if (isset($visited[$difatSectorId]))
			{
				throw new MalformedContainer();
			}
			$visited[$difatSectorId] = true;

			$sector = $container->readSector($difatSectorId);
			for ($i = 0; $i < $perSector && count($ids) < $fatSectorCount; $i++)
			{
				$ids[] = $this->readUint32($sector, $i * 4);
			}
			$difatSectorId = $this->readUint32($sector, $perSector * 4);
		}

		return $ids;
	}

	/**
	 * The name of a stream entry, or null for any other entry.
	 */
	private function readStreamName(string $entry): ?string
	{
		if (strlen($entry) < self::DIRECTORY_ENTRY_LENGTH || ord($entry[66]) !== self::ENTRY_TYPE_STREAM)
		{
			return null;
		}

		$nameLength = $this->readUint16($entry, 64);
		if ($nameLength < 2 || $nameLength > 64 || $nameLength % 2 !== 0)
		{
			return null;
		}

		// The names looked for are ASCII: UTF-16LE of them is every byte followed by a zero.
		$name = '';
		for ($i = 0; $i < $nameLength - 2; $i += 2)
		{
			if ($entry[$i + 1] !== "\0")
			{
				return null;
			}
			$name .= $entry[$i];
		}

		return $name;
	}

	private function readUint16(string $bytes, int $offset): int
	{
		return unpack('v', $bytes, $offset)[1];
	}

	private function readUint32(string $bytes, int $offset): int
	{
		return unpack('V', $bytes, $offset)[1];
	}
}
