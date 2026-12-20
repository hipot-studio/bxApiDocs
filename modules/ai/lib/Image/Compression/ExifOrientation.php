<?php

declare(strict_types=1);

namespace Bitrix\AI\Image\Compression;

/**
 * Reads the EXIF orientation of a JPEG from its APP1 segment without the exif extension.
 */
final class ExifOrientation
{
	public const NORMAL = 1;

	private const TAG_ORIENTATION = 0x0112;
	private const TYPE_SHORT = 3;
	private const MARKER_APP1 = 0xE1;
	private const MARKER_SOS = 0xDA;
	private const MARKER_EOI = 0xD9;
	private const EXIF_HEADER = "Exif\x00\x00";
	private const IFD_ENTRY_SIZE = 12;

	/**
	 * Returns the orientation (1-8) of the JPEG bytes; 1 when there is no valid orientation tag.
	 *
	 * @param string $jpegBytes
	 * @return int
	 */
	public static function read(string $jpegBytes): int
	{
		$tiff = self::findExifTiff($jpegBytes);
		$orientation = $tiff === null ? null : self::readOrientationTag($tiff);

		return ($orientation !== null && $orientation >= 1 && $orientation <= 8) ? $orientation : self::NORMAL;
	}

	private static function findExifTiff(string $jpeg): ?string
	{
		$length = strlen($jpeg);
		if ($length < 4 || $jpeg[0] !== "\xFF" || $jpeg[1] !== "\xD8")
		{
			return null;
		}

		$offset = 2;
		while ($offset + 4 <= $length && $jpeg[$offset] === "\xFF")
		{
			$marker = ord($jpeg[$offset + 1]);
			if ($marker === 0xFF)
			{
				// fill byte before a marker
				$offset++;

				continue;
			}
			if ($marker === self::MARKER_SOS || $marker === self::MARKER_EOI)
			{
				return null;
			}

			$segmentLength = self::readUint16($jpeg, $offset + 2, false);
			if ($segmentLength < 2 || $offset + 2 + $segmentLength > $length)
			{
				return null;
			}

			$payload = substr($jpeg, $offset + 4, $segmentLength - 2);
			if ($marker === self::MARKER_APP1 && str_starts_with($payload, self::EXIF_HEADER))
			{
				return substr($payload, strlen(self::EXIF_HEADER));
			}

			$offset += 2 + $segmentLength;
		}

		return null;
	}

	private static function readOrientationTag(string $tiff): ?int
	{
		$byteOrder = substr($tiff, 0, 2);
		if ($byteOrder !== 'II' && $byteOrder !== 'MM')
		{
			return null;
		}
		$littleEndian = $byteOrder === 'II';

		$ifdOffset = self::readUint32($tiff, 4, $littleEndian);
		$entries = self::readUint16($tiff, $ifdOffset ?? -1, $littleEndian);
		if ($entries === null)
		{
			return null;
		}

		for ($i = 0; $i < $entries; $i++)
		{
			$entry = $ifdOffset + 2 + $i * self::IFD_ENTRY_SIZE;
			$tag = self::readUint16($tiff, $entry, $littleEndian);
			if ($tag === null)
			{
				return null;
			}
			if ($tag === self::TAG_ORIENTATION)
			{
				if (self::readUint16($tiff, $entry + 2, $littleEndian) !== self::TYPE_SHORT)
				{
					return null;
				}

				return self::readUint16($tiff, $entry + 8, $littleEndian);
			}
		}

		return null;
	}

	private static function readUint16(string $bytes, int $offset, bool $littleEndian): ?int
	{
		if ($offset < 0 || $offset + 2 > strlen($bytes))
		{
			return null;
		}

		return unpack($littleEndian ? 'v' : 'n', $bytes, $offset)[1];
	}

	private static function readUint32(string $bytes, int $offset, bool $littleEndian): ?int
	{
		if ($offset < 0 || $offset + 4 > strlen($bytes))
		{
			return null;
		}

		return unpack($littleEndian ? 'V' : 'N', $bytes, $offset)[1];
	}
}
