<?php

namespace Bitrix\Landing\Markup\Editor;

/**
 * Reads the format, the size, the animation, the metadata and the orientation of an uploaded picture
 * without GD and exif (ADR 3): the processor decides by them whether and how to decode.
 *
 * Only PNG, JPEG, WebP and GIF are told; anything else is null. Every length of a segment or a chunk is
 * checked against the end of the bytes: a broken or truncated picture ends the walk, never reads past it.
 * An incomplete JPEG walk may leave metadata undiscovered, so inspection reports possible metadata.
 * GIF is not walked: it is never processed.
 *
 * The same walk cuts the metadata it tells out of the bytes (withoutMetadata): an engine of main may write
 * again what it has read (Imagick keeps the profiles), so the processor gives it the bytes without them.
 */
final class UploadImageInspector
{
	private const FORMATS = [
		IMAGETYPE_JPEG => 'jpeg',
		IMAGETYPE_PNG => 'png',
		IMAGETYPE_WEBP => 'webp',
		IMAGETYPE_GIF => 'gif',
	];

	private const PNG_SIGNATURE = "\x89PNG\r\n\x1a\n";
	private const PNG_XMP_KEYWORD = 'XML:com.adobe.xmp';
	// the keywords of the text chunks ImageMagick and exiftool keep Exif, XMP and IPTC in, in lower case
	private const PNG_RAW_PROFILE_KEYWORDS = [
		'raw profile type exif',
		'raw profile type xmp',
		'raw profile type iptc',
		'raw profile type app1',
	];
	private const PNG_KEYWORD_MAX_LENGTH = 79;
	private const PNG_IHDR_LENGTH = 13;
	private const PNG_IHDR_COLOR_TYPE_OFFSET = 9;
	// gray, truecolor and palette: without tRNS no pixel of them is transparent
	private const PNG_OPAQUE_TYPES = [0, 2, 3];
	// gray and truecolor: tRNS gives the one color of their transparent pixels
	private const PNG_COLOR_KEY_TYPES = [0, 2];
	private const EXIF_PREFIX = "Exif\0\0";
	private const XMP_PREFIXES = ["http://ns.adobe.com/xap/1.0/\0", "http://ns.adobe.com/xmp/extension/\0"];

	private const JPEG_SOS = 0xDA;
	private const JPEG_EOI = 0xD9;
	private const JPEG_APP1 = 0xE1;
	private const JPEG_APP13 = 0xED;
	// SOF0...SOF15 without DHT, JPG and DAC
	private const JPEG_SOF = [0xC0, 0xC1, 0xC2, 0xC3, 0xC5, 0xC6, 0xC7, 0xC9, 0xCA, 0xCB, 0xCD, 0xCE, 0xCF];
	// SOF2, SOF6, SOF10 and SOF14: libjpeg holds the coefficients of the whole frame to decode them
	private const JPEG_SOF_PROGRESSIVE = [0xC2, 0xC6, 0xCA, 0xCE];

	private const WEBP_FLAG_ANIMATION = 0x02;
	private const WEBP_FLAG_XMP = 0x04;
	private const WEBP_FLAG_EXIF = 0x08;
	private const WEBP_METADATA_CHUNKS = ['EXIF', 'XMP '];

	private const TIFF_ORIENTATION_TAG = 0x0112;
	private const ORIENTATION_NONE = 1;

	public function inspect(string $bytes): ?UploadImageFacts
	{
		if ($bytes === '')
		{
			return null;
		}

		$info = @getimagesizefromstring($bytes);
		if (!is_array($info) || !isset(self::FORMATS[$info[2] ?? null]))
		{
			return null;
		}

		$width = (int)$info[0];
		$height = (int)$info[1];
		if ($width < 1 || $height < 1)
		{
			return null;
		}

		$format = self::FORMATS[$info[2]];

		return match ($format)
		{
			'jpeg' => $this->inspectJpeg($bytes, $width, $height, ($info['channels'] ?? null) === 4),
			'png' => $this->inspectPng($bytes, $width, $height),
			'webp' => $this->inspectWebp($bytes, $width, $height),
			default => new UploadImageFacts($format, $width, $height, false, false, self::ORIENTATION_NONE, false),
		};
	}

	/**
	 * The bytes of a JPEG, PNG or WebP without the segments and chunks of Exif, XMP and IPTC the inspection
	 * tells, the pixels and the rest kept as they are; any other bytes are given as they are. The walk stops
	 * where the structure breaks and keeps the rest of the bytes from there.
	 */
	public function withoutMetadata(string $bytes): string
	{
		if (str_starts_with($bytes, "\xFF\xD8"))
		{
			return $this->jpegWithoutMetadata($bytes);
		}
		if (str_starts_with($bytes, self::PNG_SIGNATURE))
		{
			return $this->pngWithoutMetadata($bytes);
		}
		if (strlen($bytes) >= 12 && str_starts_with($bytes, 'RIFF') && substr($bytes, 8, 4) === 'WEBP')
		{
			return $this->webpWithoutMetadata($bytes);
		}

		return $bytes;
	}

	private function inspectJpeg(string $bytes, int $width, int $height, bool $cmyk): UploadImageFacts
	{
		$hasMetadata = false;
		$progressive = false;
		$orientation = self::ORIENTATION_NONE;
		$segments = $this->walkJpegSegments($bytes);
		foreach ($segments as [$marker, , $dataStart, $dataLength])
		{
			if ($this->isJpegMetadata($bytes, $marker, $dataStart, $dataLength))
			{
				$hasMetadata = true;
				if (
					$marker === self::JPEG_APP1
					&& $this->startsWithAt($bytes, $dataStart, $dataLength, self::EXIF_PREFIX)
				)
				{
					$prefixLength = strlen(self::EXIF_PREFIX);
					$orientation = $this->readTiffOrientation(
						$bytes,
						$dataStart + $prefixLength,
						$dataLength - $prefixLength,
					);
				}
			}
			elseif (in_array($marker, self::JPEG_SOF, true))
			{
				$progressive = $progressive || in_array($marker, self::JPEG_SOF_PROGRESSIVE, true);
				if ($dataLength >= 6 && ord($bytes[$dataStart + 5]) === 4)
				{
					$cmyk = true;
				}
			}
		}

		return new UploadImageFacts(
			'jpeg',
			$width,
			$height,
			false,
			$hasMetadata || !$segments->getReturn(),
			$orientation,
			$cmyk,
			$progressive,
		);
	}

	private function inspectPng(string $bytes, int $width, int $height): UploadImageFacts
	{
		$animated = false;
		$hasMetadata = false;
		$seenPixels = false;
		$colorType = null;
		$hasTrns = false;
		$orientation = self::ORIENTATION_NONE;
		$length = strlen($bytes);
		$position = strlen(self::PNG_SIGNATURE);

		while ($position + 8 <= $length)
		{
			$chunkLength = unpack('N', $bytes, $position)[1];
			$type = substr($bytes, $position + 4, 4);
			$dataStart = $position + 8;
			if ($chunkLength > $length - $dataStart)
			{
				break;
			}

			if ($type === 'IHDR' && $chunkLength >= self::PNG_IHDR_LENGTH)
			{
				$colorType = ord($bytes[$dataStart + self::PNG_IHDR_COLOR_TYPE_OFFSET]);
			}
			elseif ($type === 'tRNS' && !$seenPixels)
			{
				$hasTrns = true;
			}
			elseif ($this->isPngMetadata($bytes, $type, $dataStart, $chunkLength))
			{
				$hasMetadata = true;
				if ($type === 'eXIf')
				{
					$orientation = $this->readTiffOrientation($bytes, $dataStart, $chunkLength);
				}
			}
			elseif ($type === 'acTL' && !$seenPixels)
			{
				$animated = true;
			}
			elseif ($type === 'IDAT')
			{
				$seenPixels = true;
			}
			elseif ($type === 'IEND')
			{
				break;
			}

			$position = $dataStart + $chunkLength + 4;
		}

		$colorKey = $hasTrns && in_array($colorType, self::PNG_COLOR_KEY_TYPES, true);

		return new UploadImageFacts(
			'png',
			$width,
			$height,
			$animated,
			$hasMetadata,
			$orientation,
			false,
			hasTransparency: $hasTrns || !in_array($colorType, self::PNG_OPAQUE_TYPES, true),
			colorKey: $colorKey,
		);
	}

	private function inspectWebp(string $bytes, int $width, int $height): UploadImageFacts
	{
		$animated = false;
		$hasMetadata = false;
		$orientation = self::ORIENTATION_NONE;
		$length = strlen($bytes);
		$position = 12;

		while ($position + 8 <= $length)
		{
			$type = substr($bytes, $position, 4);
			$chunkLength = unpack('V', $bytes, $position + 4)[1];
			$dataStart = $position + 8;
			if ($chunkLength > $length - $dataStart)
			{
				break;
			}

			if ($type === 'VP8X' && $chunkLength >= 1)
			{
				$flags = ord($bytes[$dataStart]);
				$animated = $animated || ($flags & self::WEBP_FLAG_ANIMATION) !== 0;
				$hasMetadata = $hasMetadata || ($flags & (self::WEBP_FLAG_EXIF | self::WEBP_FLAG_XMP)) !== 0;
			}
			elseif ($type === 'ANIM' || $type === 'ANMF')
			{
				$animated = true;
			}
			elseif ($type === 'EXIF')
			{
				$hasMetadata = true;
				$prefixLength = $this->startsWithAt($bytes, $dataStart, $chunkLength, self::EXIF_PREFIX)
					? strlen(self::EXIF_PREFIX)
					: 0
				;
				$orientation = $this->readTiffOrientation(
					$bytes,
					$dataStart + $prefixLength,
					$chunkLength - $prefixLength,
				);
			}
			elseif (in_array($type, self::WEBP_METADATA_CHUNKS, true))
			{
				$hasMetadata = true;
			}

			$position = $dataStart + $chunkLength + ($chunkLength % 2);
		}

		return new UploadImageFacts('webp', $width, $height, $animated, $hasMetadata, $orientation, false);
	}

	private function jpegWithoutMetadata(string $bytes): string
	{
		$kept = '';
		$keptStart = 0;

		foreach ($this->walkJpegSegments($bytes) as [$marker, $start, $dataStart, $dataLength])
		{
			if ($this->isJpegMetadata($bytes, $marker, $dataStart, $dataLength))
			{
				$kept .= substr($bytes, $keptStart, $start - $keptStart);
				$keptStart = $dataStart + $dataLength;
			}
		}

		return $keptStart === 0 ? $bytes : $kept . substr($bytes, $keptStart);
	}

	/**
	 * @return \Generator<int, array{int, int, int, int}, void, bool> Whether EOI was reached.
	 */
	private function walkJpegSegments(string $bytes): \Generator
	{
		$length = strlen($bytes);
		$position = 2;
		$inScan = false;

		while ($position < $length)
		{
			if ($inScan)
			{
				$nextMarker = strpos($bytes, "\xFF", $position);
				if ($nextMarker === false)
				{
					break;
				}
				$position = $nextMarker;
			}
			elseif ($bytes[$position] !== "\xFF")
			{
				break;
			}

			$start = $position;
			do
			{
				$position++;
			}
			while ($position < $length && $bytes[$position] === "\xFF");

			if ($position >= $length)
			{
				break;
			}

			$marker = ord($bytes[$position++]);
			if ($marker === self::JPEG_EOI)
			{
				return true;
			}
			// A stuffed FF and restart markers are part of the scan data.
			if ($marker === 0x01 || ($marker >= 0xD0 && $marker <= 0xD7) || ($inScan && $marker === 0x00))
			{
				continue;
			}
			if ($marker === 0x00 || $marker === 0xD8 || $position + 2 > $length)
			{
				break;
			}

			$segmentLength = unpack('n', $bytes, $position)[1];
			if ($segmentLength < 2 || $segmentLength > $length - $position)
			{
				break;
			}

			yield [$marker, $start, $position + 2, $segmentLength - 2];

			$position += $segmentLength;
			$inScan = $marker === self::JPEG_SOS;
		}

		return false;
	}

	private function pngWithoutMetadata(string $bytes): string
	{
		$length = strlen($bytes);
		$position = strlen(self::PNG_SIGNATURE);
		$kept = substr($bytes, 0, $position);

		while ($position + 8 <= $length)
		{
			$chunkLength = unpack('N', $bytes, $position)[1];
			$type = substr($bytes, $position + 4, 4);
			$dataStart = $position + 8;
			if ($chunkLength > $length - $dataStart - 4)
			{
				break;
			}

			$end = $dataStart + $chunkLength + 4;
			if (!$this->isPngMetadata($bytes, $type, $dataStart, $chunkLength))
			{
				$kept .= substr($bytes, $position, $end - $position);
			}
			$position = $end;
		}

		return $kept . substr($bytes, $position);
	}

	/**
	 * Without the EXIF and XMP chunks and their flags of VP8X; the size of RIFF is made less by the bytes cut.
	 */
	private function webpWithoutMetadata(string $bytes): string
	{
		$length = strlen($bytes);
		$position = 12;
		$kept = '';

		while ($position + 8 <= $length)
		{
			$type = substr($bytes, $position, 4);
			$chunkLength = unpack('V', $bytes, $position + 4)[1];
			$dataStart = $position + 8;
			if ($chunkLength > $length - $dataStart)
			{
				break;
			}

			$end = min($length, $dataStart + $chunkLength + ($chunkLength % 2));
			if ($type === 'VP8X' && $chunkLength >= 1)
			{
				$chunk = substr($bytes, $position, $end - $position);
				$chunk[8] = chr(ord($chunk[8]) & ~(self::WEBP_FLAG_EXIF | self::WEBP_FLAG_XMP));
				$kept .= $chunk;
			}
			elseif (!in_array($type, self::WEBP_METADATA_CHUNKS, true))
			{
				$kept .= substr($bytes, $position, $end - $position);
			}
			$position = $end;
		}

		$kept .= substr($bytes, $position);
		$riffSize = unpack('V', $bytes, 4)[1] - ($length - 12 - strlen($kept));

		return 'RIFF' . pack('V', max(4, $riffSize)) . 'WEBP' . $kept;
	}

	/**
	 * An APP1 of Exif or XMP, or an APP13 (IPTC in the resources of Photoshop).
	 */
	private function isJpegMetadata(string $bytes, int $marker, int $dataStart, int $dataLength): bool
	{
		if ($marker === self::JPEG_APP13)
		{
			return true;
		}
		if ($marker !== self::JPEG_APP1)
		{
			return false;
		}

		foreach ([self::EXIF_PREFIX, ...self::XMP_PREFIXES] as $prefix)
		{
			if ($this->startsWithAt($bytes, $dataStart, $dataLength, $prefix))
			{
				return true;
			}
		}

		return false;
	}

	/**
	 * An eXIf chunk, an iTXt of XMP, or a text chunk of a raw profile of Exif, XMP or IPTC.
	 */
	private function isPngMetadata(string $bytes, string $type, int $dataStart, int $chunkLength): bool
	{
		if ($type === 'eXIf')
		{
			return true;
		}
		if ($type !== 'tEXt' && $type !== 'zTXt' && $type !== 'iTXt')
		{
			return false;
		}

		$keyword = $this->readPngKeyword($bytes, $dataStart, $chunkLength);

		return ($type === 'iTXt' && $keyword === self::PNG_XMP_KEYWORD)
			|| ($keyword !== null && in_array(strtolower($keyword), self::PNG_RAW_PROFILE_KEYWORDS, true))
		;
	}

	/**
	 * The orientation tag of IFD0 of a TIFF structure in either byte order; 1 when it is absent,
	 * out of 1..8 or the structure is broken.
	 */
	private function readTiffOrientation(string $bytes, int $start, int $length): int
	{
		if ($length < 8)
		{
			return self::ORIENTATION_NONE;
		}

		$order = substr($bytes, $start, 2);
		if ($order === 'II')
		{
			$short = 'v';
			$long = 'V';
		}
		elseif ($order === 'MM')
		{
			$short = 'n';
			$long = 'N';
		}
		else
		{
			return self::ORIENTATION_NONE;
		}

		if (unpack($short, $bytes, $start + 2)[1] !== 42)
		{
			return self::ORIENTATION_NONE;
		}

		$ifd = unpack($long, $bytes, $start + 4)[1];
		if ($ifd < 8 || $ifd > $length - 2)
		{
			return self::ORIENTATION_NONE;
		}

		$count = unpack($short, $bytes, $start + $ifd)[1];
		for ($i = 0; $i < $count; $i++)
		{
			$entry = $ifd + 2 + $i * 12;
			if ($entry + 12 > $length)
			{
				break;
			}
			if (unpack($short, $bytes, $start + $entry)[1] !== self::TIFF_ORIENTATION_TAG)
			{
				continue;
			}

			// a SHORT value sits in the first two bytes of the value field
			$value = unpack($short, $bytes, $start + $entry + 8)[1];

			return ($value >= 1 && $value <= 8) ? $value : self::ORIENTATION_NONE;
		}

		return self::ORIENTATION_NONE;
	}

	/**
	 * The keyword a text chunk of PNG starts with, up to its null separator; null without the separator.
	 */
	private function readPngKeyword(string $bytes, int $start, int $available): ?string
	{
		$end = strpos(substr($bytes, $start, min($available, self::PNG_KEYWORD_MAX_LENGTH + 1)), "\0");

		return $end === false ? null : substr($bytes, $start, $end);
	}

	private function startsWithAt(string $bytes, int $start, int $available, string $prefix): bool
	{
		$prefixLength = strlen($prefix);

		return $available >= $prefixLength && substr_compare($bytes, $prefix, $start, $prefixLength) === 0;
	}
}
