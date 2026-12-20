<?php

declare(strict_types=1);

namespace Bitrix\Disk\Document\Flipchart\Comment;

use Bitrix\Disk\Internal\Service\Svg\SvgSanitizer;
use Bitrix\Main\Error;
use Bitrix\Main\File\Image;
use Bitrix\Main\Result;

/**
 * What may become a public file: the extension against the white list of the contract and the bytes
 * against the format the extension claims.
 *
 * A raster image is confirmed by the reader of the kernel; `heic` and `heif` are confirmed by the
 * ISO-BMFF signature, which that reader does not parse. An SVG is not confirmed but rebuilt: the
 * document is parsed without the network, everything outside the closed lists below is dropped, and
 * what is stored is the result of the rebuild, never the bytes that came in. A document that cannot
 * be rebuilt safely is refused as an unsupported format, and so is every other refusal here: the
 * answer never tells which check the file failed.
 */
final class AttachmentValidator
{
	private const ERROR_UNSUPPORTED = 'unavailable_file_ext';

	private const SVG_EXTENSION = 'svg';

	private const ALLOWED_EXTENSIONS = ['png', 'bmp', 'webp', 'jpg', 'jpeg', 'gif', 'heic', 'heif', 'svg'];

	private const RASTER_FORMATS = [
		'png' => Image::FORMAT_PNG,
		'bmp' => Image::FORMAT_BMP,
		'webp' => Image::FORMAT_WEBP,
		'jpg' => Image::FORMAT_JPEG,
		'jpeg' => Image::FORMAT_JPEG,
		'gif' => Image::FORMAT_GIF,
	];

	private const HEIF_EXTENSIONS = ['heic', 'heif'];
	private const HEIF_BRANDS = ['heic', 'heix', 'hevc', 'hevx', 'heim', 'heis', 'hevm', 'hevs', 'mif1', 'msf1'];

	/**
	 * @return Result On success `getData()['extension']` is the confirmed extension and
	 *     `getData()['content']` holds the bytes to store instead of the uploaded ones, or `null`
	 *     when the uploaded file is stored as it is.
	 */
	public function validate(string $tmpName, string $originalName): Result
	{
		$extension = mb_strtolower((string)pathinfo($originalName, PATHINFO_EXTENSION));
		if (!in_array($extension, self::ALLOWED_EXTENSIONS, true))
		{
			return self::unsupported();
		}

		if ($extension === self::SVG_EXTENSION)
		{
			$sanitized = $this->sanitizeSvg($tmpName);

			return $sanitized === null ? self::unsupported() : self::accept($extension, $sanitized);
		}

		if (in_array($extension, self::HEIF_EXTENSIONS, true))
		{
			return self::isHeif($tmpName) ? self::accept($extension) : self::unsupported();
		}

		return self::isRaster($tmpName, $extension) ? self::accept($extension) : self::unsupported();
	}

	private static function isRaster(string $tmpName, string $extension): bool
	{
		try
		{
			$info = (new Image($tmpName))->getInfo();
		}
		catch (\Throwable)
		{
			return false;
		}

		return $info !== null && $info->getFormat() === self::RASTER_FORMATS[$extension];
	}

	/**
	 * ISO-BMFF puts the box length first and the type right after it; the brand that follows tells a
	 * still image of the HEIF family from the other containers built on the same box.
	 */
	private static function isHeif(string $tmpName): bool
	{
		$header = @file_get_contents($tmpName, false, null, 0, 12);
		if (!is_string($header) || strlen($header) < 12)
		{
			return false;
		}

		return substr($header, 4, 4) === 'ftyp'
			&& in_array(strtolower(substr($header, 8, 4)), self::HEIF_BRANDS, true)
		;
	}

	/**
	 * @return string|null The rebuilt document, or `null` when it cannot be rebuilt.
	 */
	private function sanitizeSvg(string $tmpName): ?string
	{
		$bytes = @file_get_contents($tmpName);
		if (!is_string($bytes))
		{
			return null;
		}

		return (new SvgSanitizer())->sanitize($bytes);
	}

	private static function accept(string $extension, ?string $content = null): Result
	{
		$result = new Result();
		$result->setData([
			'extension' => $extension,
			'content' => $content,
		]);

		return $result;
	}

	private static function unsupported(): Result
	{
		$result = new Result();
		$result->addError(
			new Error('File format is not supported.', self::ERROR_UNSUPPORTED, ['status' => 415]),
		);

		return $result;
	}
}
