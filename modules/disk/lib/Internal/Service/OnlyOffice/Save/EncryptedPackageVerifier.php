<?php
declare(strict_types=1);

namespace Bitrix\Disk\Internal\Service\OnlyOffice\Save;

/**
 * Tells a whole Office document protected with a password from a truncated one.
 *
 * An editor encrypts such a document into a compound file (MS-CFB) with the streams EncryptionInfo and
 * EncryptedPackage (MS-OFFCRYPTO) instead of a zip archive. Without the password the package cannot be
 * opened, so the check stays with the container: the sector tables are read, both streams must hang
 * from the root storage, every sector of them must lie within the file and belong to them alone, and no
 * allocated sector may lie beyond its end. The sectors of the streams themselves are never read.
 *
 * The file comes from the network, so nothing in it is trusted to bound the work: the tables are kept as
 * raw bytes, their size is bounded by the size of the file, directory entries are read one by one, a
 * chain of a known size is walked no further than that size, and the owner of every sector is a bit.
 */
final class EncryptedPackageVerifier
{
	public const SIGNATURE = "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1";

	private const HEADER_SIZE = 512;
	private const MINI_SECTOR_SIZE = 64;
	private const MINI_STREAM_CUTOFF = 4096;
	private const HEADER_DIFAT_ENTRIES = 109;
	private const DIRECTORY_ENTRY_SIZE = 128;
	private const MAX_REGULAR_SECTOR = 0xFFFFFFFA;
	private const END_OF_CHAIN = 0xFFFFFFFE;
	private const NO_STREAM = 0xFFFFFFFF;
	private const ROOT_OBJECT = 5;
	private const STORAGE_OBJECT = 1;
	private const STREAM_OBJECT = 2;
	private const MIN_STREAM_SIZE = 8;
	// An encrypted package holds a handful of entries in its directory; far more is not a package.
	private const MAX_DIRECTORY_ENTRIES = 1024;
	private const REQUIRED_STREAMS = ['EncryptionInfo', 'EncryptedPackage'];

	/** @var resource */
	private $handle;
	private int $fileSize;
	private int $sectorSize;
	private int $headerSize;
	private int $sectorCount;
	private int $fullSectorCount;
	private bool $isVersion3;
	private bool $isPartialSectorChecked = false;
	private string $fat = '';
	/** One bit a sector: set once a chain has taken the sector. */
	private string $owned = '';
	/** @var int[] */
	private array $directorySectors = [];

	public static function isCompoundFile(string $filePath): bool
	{
		$handle = @fopen($filePath, 'rb');
		if ($handle === false)
		{
			return false;
		}

		$signature = fread($handle, strlen(self::SIGNATURE));
		fclose($handle);

		return $signature === self::SIGNATURE;
	}

	/**
	 * @return string|null what is wrong with the container, or null for a whole encrypted package.
	 */
	public function findDefect(string $filePath, int $fileSize): ?string
	{
		$handle = @fopen($filePath, 'rb');
		if ($handle === false)
		{
			return 'the file cannot be read';
		}

		$this->handle = $handle;
		$this->fileSize = $fileSize;

		try
		{
			$this->inspect();

			return null;
		}
		catch (\UnexpectedValueException $exception)
		{
			return $exception->getMessage();
		}
		finally
		{
			fclose($handle);
			$this->isPartialSectorChecked = false;
			$this->fat = '';
			$this->owned = '';
			$this->directorySectors = [];
		}
	}

	private function inspect(): void
	{
		$header = $this->read(0, self::HEADER_SIZE, 'the header is cut short');
		$fields = unpack('vminor/vmajor/vbyteOrder/vsectorShift/vminiSectorShift', $header, 0x18);
		$isVersion3 = $fields['major'] === 3 && $fields['sectorShift'] === 9;
		$isVersion4 = $fields['major'] === 4 && $fields['sectorShift'] === 12;
		if ($fields['byteOrder'] !== 0xFFFE || !($isVersion3 || $isVersion4) || $fields['miniSectorShift'] !== 6)
		{
			throw new \UnexpectedValueException('the header is not one of a compound file');
		}

		$this->isVersion3 = $isVersion3;
		$this->sectorSize = 1 << $fields['sectorShift'];
		$this->headerSize = $isVersion3 ? self::HEADER_SIZE : $this->sectorSize;
		if ($this->fileSize <= $this->headerSize)
		{
			throw new \UnexpectedValueException('the file holds no sectors');
		}
		$this->sectorCount = intdiv($this->fileSize - $this->headerSize + $this->sectorSize - 1, $this->sectorSize);
		$this->fullSectorCount = intdiv($this->fileSize - $this->headerSize, $this->sectorSize);
		$this->owned = str_repeat("\0", intdiv($this->sectorCount + 7, 8));

		$tables = unpack(
			'VfatSectors/VdirectoryStart/Vtransaction/VminiStreamCutoff/VminiFatStart/VminiFatSectors'
			. '/VdifatStart/VdifatSectors',
			$header,
			0x2C,
		);
		if ($tables['miniStreamCutoff'] !== self::MINI_STREAM_CUTOFF)
		{
			throw new \UnexpectedValueException('the header is not one of a compound file');
		}

		$this->fat = $this->readTable($this->collectFatSectors($header, $tables), $this->sectorCount, true);
		$this->directorySectors = $this->followChain($tables['directoryStart'], 'the directory');
		foreach ($this->directorySectors as $sector)
		{
			if ($sector >= $this->fullSectorCount)
			{
				throw new \UnexpectedValueException('the directory is cut short');
			}
		}

		$root = $this->readDirectoryEntry(0);
		if ($root === null || $root['type'] !== self::ROOT_OBJECT)
		{
			throw new \UnexpectedValueException('the directory has no root');
		}

		[$required, $others] = $this->collectStreams($root['child']);
		if ($root['size'] > 0)
		{
			$this->checkStream($root['start'], $root['size'], 'the mini stream');
		}
		$miniSectorCount = intdiv($root['size'] + self::MINI_SECTOR_SIZE - 1, self::MINI_SECTOR_SIZE);
		$miniOwned = str_repeat("\0", intdiv($miniSectorCount + 7, 8));
		$miniFat = null;

		foreach (self::REQUIRED_STREAMS as $name)
		{
			$stream = $required[$name] ?? null;
			if ($stream === null)
			{
				throw new \UnexpectedValueException("the compound file is not an encrypted package, no {$name}");
			}
			if ($stream['size'] < self::MIN_STREAM_SIZE)
			{
				throw new \UnexpectedValueException("{$name} is empty");
			}

			$this->checkEntryStream($stream, $name, $root['size'], $tables, $miniFat, $miniOwned);
		}

		// The other streams are walked too, so that no sector of the two is shared with them.
		foreach ($others as $stream)
		{
			if ($stream['size'] > 0)
			{
				$this->checkEntryStream($stream, 'a stream of the package', $root['size'], $tables, $miniFat, $miniOwned);
			}
		}

		// A file of whole sectors may end with a partial one only as the tail of a stream measured above.
		if ($this->sectorCount !== $this->fullSectorCount && !$this->isPartialSectorChecked)
		{
			throw new \UnexpectedValueException('the last sector of the file is cut short');
		}
	}

	/**
	 * A stream of the cutoff size and more lies in sectors of the file, a smaller one in the mini stream.
	 *
	 * @param array{start: int, size: int} $stream
	 */
	private function checkEntryStream(
		array $stream,
		string $name,
		int $miniStreamSize,
		array $tables,
		?string &$miniFat,
		string &$miniOwned,
	): void
	{
		if ($stream['size'] >= self::MINI_STREAM_CUTOFF)
		{
			$this->checkStream($stream['start'], $stream['size'], $name);

			return;
		}

		$miniSectorCount = intdiv($miniStreamSize + self::MINI_SECTOR_SIZE - 1, self::MINI_SECTOR_SIZE);
		if ($miniFat === null)
		{
			$miniFat = $this->readMiniFat($tables['miniFatStart'], $tables['miniFatSectors'], $miniSectorCount);
		}

		// The mini stream is measured to the byte: a mini sector past its end holds nothing of the stream.
		$expected = intdiv($stream['size'] + self::MINI_SECTOR_SIZE - 1, self::MINI_SECTOR_SIZE);
		$last = $this->walkChain(
			$stream['start'],
			$expected,
			$miniFat,
			$miniOwned,
			intdiv($miniStreamSize, self::MINI_SECTOR_SIZE),
			$name,
		);
		$tail = $stream['size'] - self::MINI_SECTOR_SIZE * ($expected - 1);
		if ($last * self::MINI_SECTOR_SIZE + $tail > $miniStreamSize)
		{
			throw new \UnexpectedValueException("{$name} is cut short");
		}
	}

	/**
	 * The first sectors of the sector table are named in the header, the rest in a chain of DIFAT sectors.
	 * Every sector of the table lies within the file, and none is named twice.
	 *
	 * @return int[]
	 */
	private function collectFatSectors(string $header, array $tables): array
	{
		$count = $tables['fatSectors'];
		if ($count <= 0 || $count > $this->fullSectorCount)
		{
			throw new \UnexpectedValueException('the sector table is out of the file');
		}

		$sectors = array_values(unpack('V' . self::HEADER_DIFAT_ENTRIES, $header, 0x4C));
		$next = $tables['difatStart'];
		for ($i = 0; $i < $tables['difatSectors'] && count($sectors) < $count; $i++)
		{
			$this->claim($this->owned, $next, 'the sector table');
			$entries = array_values(unpack('V*', $this->readSector($next)));
			$next = (int)array_pop($entries);
			array_push($sectors, ...$entries);
		}

		$sectors = array_slice($sectors, 0, $count);
		if (count($sectors) !== $count)
		{
			throw new \UnexpectedValueException('the sector table is cut short');
		}
		foreach ($sectors as $sector)
		{
			if ($sector >= $this->fullSectorCount)
			{
				throw new \UnexpectedValueException('the sector table is out of the file');
			}
			$this->claim($this->owned, $sector, 'the sector table');
		}

		return $sectors;
	}

	/**
	 * The mini sector table may outgrow a mini stream that has shrunk; the entries past it are not kept.
	 */
	private function readMiniFat(int $start, int $declaredSectors, int $miniSectorCount): string
	{
		$sectors = $this->followChain($start, 'the mini sector table');
		if (count($sectors) !== $declaredSectors)
		{
			throw new \UnexpectedValueException('the mini sector table is cut short');
		}

		return $this->readTable($sectors, $miniSectorCount, false);
	}

	/**
	 * Keeps the entries of the first $entries sectors only, so the memory is bounded by the file and not by
	 * the table. A transfer cut short may keep both streams whole and lose the sectors of another one at the
	 * tail: with $restMustBeFree the entries past the end of the file must be free.
	 *
	 * @param int[] $sectors
	 */
	private function readTable(array $sectors, int $entries, bool $restMustBeFree): string
	{
		$length = $entries * 4;
		$table = '';
		foreach ($sectors as $sector)
		{
			$data = $this->readSector($sector);
			$kept = max(0, min(strlen($data), $length - strlen($table)));
			$table .= substr($data, 0, $kept);

			if ($restMustBeFree && strspn($data, "\xFF", $kept) !== strlen($data) - $kept)
			{
				throw new \UnexpectedValueException('the file is cut short of its allocated sectors');
			}
		}

		return $table;
	}

	/**
	 * Walks the whole tree of the directory from the root, storages included. The two streams of the
	 * package are the ones right under the root: an entry cut off from the root cannot be opened by an
	 * editor, whatever its name. Every other stream is returned too, for its sectors to be accounted for.
	 *
	 * @return array{0: array<string, array>, 1: array<int, array>} the two streams by name, the others.
	 */
	private function collectStreams(int $rootChild): array
	{
		$wanted = [];
		foreach (self::REQUIRED_STREAMS as $name)
		{
			$wanted[implode("\0", str_split($name)) . "\0"] = $name;
		}

		$required = [];
		$others = [];
		$visited = [];
		$pending = [[$rootChild, true]];
		while ($pending)
		{
			[$index, $isUnderRoot] = array_pop($pending);
			if ($index === self::NO_STREAM || isset($visited[$index]))
			{
				continue;
			}
			if (count($visited) >= self::MAX_DIRECTORY_ENTRIES)
			{
				throw new \UnexpectedValueException('the directory of the compound file holds too many entries');
			}
			$visited[$index] = true;

			$entry = $this->readDirectoryEntry($index);
			if ($entry === null)
			{
				throw new \UnexpectedValueException('the directory refers to an entry out of it');
			}

			if ($entry['type'] === self::STREAM_OBJECT)
			{
				$name = $isUnderRoot ? ($wanted[$entry['name']] ?? null) : null;
				if ($name !== null && !isset($required[$name]))
				{
					$required[$name] = $entry;
				}
				else
				{
					$others[] = $entry;
				}
			}
			elseif ($entry['type'] === self::STORAGE_OBJECT)
			{
				$pending[] = [$entry['child'], false];
			}

			$pending[] = [$entry['left'], $isUnderRoot];
			$pending[] = [$entry['right'], $isUnderRoot];
		}

		return [$required, $others];
	}

	/**
	 * @return array{name: string, type: int, left: int, right: int, child: int, start: int, size: int}|null
	 */
	private function readDirectoryEntry(int $index): ?array
	{
		$entriesPerSector = intdiv($this->sectorSize, self::DIRECTORY_ENTRY_SIZE);
		$sector = $this->directorySectors[intdiv($index, $entriesPerSector)] ?? null;
		if ($sector === null)
		{
			return null;
		}

		$data = $this->read(
			$this->headerSize + $sector * $this->sectorSize + ($index % $entriesPerSector) * self::DIRECTORY_ENTRY_SIZE,
			self::DIRECTORY_ENTRY_SIZE,
			'the directory is cut short',
		);
		$entry = unpack('vnameLength/Ctype/Ccolor/Vleft/Vright/Vchild', $data, 64)
			+ unpack('Vstart/VsizeLow/VsizeHigh', $data, 116)
		;
		$nameLength = $entry['nameLength'] >= 2 && $entry['nameLength'] <= 64 ? $entry['nameLength'] - 2 : 0;

		return [
			'name' => substr($data, 0, $nameLength),
			'type' => $entry['type'],
			'left' => $entry['left'],
			'right' => $entry['right'],
			'child' => $entry['child'],
			'start' => $entry['start'],
			'size' => $this->readSize($entry['sizeLow'], $entry['sizeHigh']),
		];
	}

	/**
	 * A version 3 file keeps the size in the low half only; the high one may carry anything. A size past the
	 * range of an integer is kept at its largest value, which no file can hold.
	 */
	private function readSize(int $low, int $high): int
	{
		if ($this->isVersion3 || $high === 0)
		{
			return $low;
		}

		return $high < 0x7FFFFFFF ? $low + $high * 0x100000000 : PHP_INT_MAX;
	}

	/**
	 * Every sector of the stream but its last must be whole within the file; the last one holds the tail.
	 */
	private function checkStream(int $start, int $size, string $name): void
	{
		if ($size > $this->fileSize)
		{
			throw new \UnexpectedValueException("{$name} is larger than the file");
		}

		$expected = intdiv($size + $this->sectorSize - 1, $this->sectorSize);
		$last = $this->walkChain($start, $expected, $this->fat, $this->owned, $this->fullSectorCount, $name);

		$tail = $size - $this->sectorSize * ($expected - 1);
		if ($this->headerSize + $last * $this->sectorSize + $tail > $this->fileSize)
		{
			throw new \UnexpectedValueException("{$name} is cut short");
		}
		if ($last === $this->fullSectorCount)
		{
			$this->isPartialSectorChecked = true;
		}
	}

	/**
	 * Walks a chain of a known length and no further: every sector is taken for the chain, every one but
	 * the last lies below $wholeLimit, and the chain ends right after its last sector.
	 *
	 * @param string $table raw entries of a sector table, four bytes each.
	 * @return int the last sector of the chain.
	 */
	private function walkChain(
		int $start,
		int $length,
		string $table,
		string &$owned,
		int $wholeLimit,
		string $name,
	): int
	{
		$sector = $start;
		$next = self::END_OF_CHAIN;
		for ($i = 0; $i < $length; $i++)
		{
			if ($sector === self::END_OF_CHAIN)
			{
				throw new \UnexpectedValueException("{$name} is cut short");
			}
			$next = $this->nextSector($table, $sector);
			$this->claim($owned, $sector, $name);
			if ($i < $length - 1)
			{
				if ($sector >= $wholeLimit)
				{
					throw new \UnexpectedValueException("{$name} is cut short");
				}
				$sector = $next;
			}
		}

		if ($next !== self::END_OF_CHAIN)
		{
			throw new \UnexpectedValueException("{$name} runs past its size");
		}

		return $sector;
	}

	/**
	 * Walks a chain of the sector table whose length is not known beforehand; every sector is whole.
	 *
	 * @return int[]
	 */
	private function followChain(int $start, string $name): array
	{
		$chain = [];
		$sector = $start;
		while ($sector !== self::END_OF_CHAIN)
		{
			$next = $this->nextSector($this->fat, $sector);
			if ($sector >= $this->fullSectorCount)
			{
				throw new \UnexpectedValueException("{$name} is cut short");
			}
			$this->claim($this->owned, $sector, $name);

			$chain[] = $sector;
			$sector = $next;
		}

		return $chain;
	}

	/**
	 * @param string $table raw entries of a sector table, four bytes each.
	 */
	private function nextSector(string $table, int $sector): int
	{
		if ($sector > self::MAX_REGULAR_SECTOR || ($sector + 1) * 4 > strlen($table))
		{
			throw new \UnexpectedValueException('a chain of sectors leads out of the file');
		}

		return unpack('V', $table, $sector * 4)[1];
	}

	/**
	 * A sector belongs to one chain only: taken twice, it is two chains crossing or one running in a loop.
	 */
	private function claim(string &$owned, int $sector, string $name): void
	{
		$byte = $sector >> 3;
		$bit = 1 << ($sector & 7);
		if ($byte >= strlen($owned))
		{
			throw new \UnexpectedValueException('a chain of sectors leads out of the file');
		}
		if (ord($owned[$byte]) & $bit)
		{
			throw new \UnexpectedValueException("{$name} shares a sector with another chain");
		}

		$owned[$byte] = chr(ord($owned[$byte]) | $bit);
	}

	private function readSector(int $sector): string
	{
		if ($sector < 0 || $sector >= $this->fullSectorCount)
		{
			throw new \UnexpectedValueException('a table of the compound file is out of the file');
		}

		return $this->read(
			$this->headerSize + $sector * $this->sectorSize,
			$this->sectorSize,
			'a table of the compound file is cut short',
		);
	}

	private function read(int $offset, int $length, string $failure): string
	{
		if (fseek($this->handle, $offset) !== 0)
		{
			throw new \UnexpectedValueException($failure);
		}

		$data = fread($this->handle, $length);
		if (!is_string($data) || strlen($data) !== $length)
		{
			throw new \UnexpectedValueException($failure);
		}

		return $data;
	}
}
