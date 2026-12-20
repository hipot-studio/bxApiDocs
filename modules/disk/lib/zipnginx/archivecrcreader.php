<?php

namespace Bitrix\Disk\ZipNginx;

/**
 * Reads CRC32 of archive entries from the central directory of a zip archive.
 */
final class ArchiveCrcReader
{
	private const END_OF_CENTRAL_DIRECTORY_SIGNATURE = "PK\x05\x06";
	private const END_OF_CENTRAL_DIRECTORY_LENGTH = 22;
	private const CENTRAL_DIRECTORY_SIGNATURE = 0x02014b50;
	private const CENTRAL_DIRECTORY_HEADER_LENGTH = 46;
	private const ZIP64_MARKER_16 = 0xFFFF;
	private const ZIP64_MARKER_32 = 0xFFFFFFFF;

	/**
	 * Returns CRC32 of the entry as stored in the central directory, or null if the archive or entry is not found.
	 *
	 * @param string $archiveContent Zip archive content.
	 * @param string $entryName Entry path inside the archive.
	 *
	 * @return int|null
	 */
	public function findCrc32(string $archiveContent, string $entryName): ?int
	{
		$endPosition = strrpos($archiveContent, self::END_OF_CENTRAL_DIRECTORY_SIGNATURE);
		if ($endPosition === false || \strlen($archiveContent) - $endPosition < self::END_OF_CENTRAL_DIRECTORY_LENGTH)
		{
			return null;
		}

		$end = unpack('ventries/Vsize', $archiveContent, $endPosition + 10);
		if ($end['entries'] === self::ZIP64_MARKER_16 || $end['size'] === self::ZIP64_MARKER_32)
		{
			return null;
		}

		// The directory immediately precedes its end record; this also tolerates bytes prepended to the archive.
		$position = $endPosition - (int)$end['size'];
		if ($position < 0)
		{
			return null;
		}

		for ($i = 0; $i < (int)$end['entries']; $i++)
		{
			if (\strlen($archiveContent) - $position < self::CENTRAL_DIRECTORY_HEADER_LENGTH)
			{
				return null;
			}

			$header = unpack(
				'Vsignature/x12/Vcrc32/x8/vnameLength/vextraLength/vcommentLength',
				$archiveContent,
				$position
			);
			if ($header['signature'] !== self::CENTRAL_DIRECTORY_SIGNATURE)
			{
				return null;
			}

			$name = substr($archiveContent, $position + self::CENTRAL_DIRECTORY_HEADER_LENGTH, $header['nameLength']);
			if ($name === $entryName)
			{
				return $header['crc32'];
			}

			$position +=
				self::CENTRAL_DIRECTORY_HEADER_LENGTH
				+ $header['nameLength']
				+ $header['extraLength']
				+ $header['commentLength']
			;
		}

		return null;
	}
}
