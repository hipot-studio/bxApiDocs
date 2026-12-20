<?php

declare(strict_types=1);

namespace Bitrix\AI\Image\Compression;

/**
 * The jpeg-v1 profile: an upright JPEG copy on white, without metadata, long side up to 2000 px, up to 1 MiB.
 * Any change of the numbers below is a new profile version.
 */
final class JpegProfileCompressor
{
	public const PROFILE = 'jpeg-v1';
	public const MAX_OUTPUT = 1048576;
	public const MAX_INPUT_BYTES = 33554432;
	public const MAX_INPUT_PIXELS = 36000000;

	private const MIN_SIDE = 16;
	/** Steps of [long side px, JPEG quality]; the first step that fits MAX_OUTPUT wins. */
	private const LADDER = [
		[2000, 85],
		[2000, 75],
		[2000, 65],
		[1600, 65],
		[1280, 65],
	];
	private const NANOSECONDS_IN_MS = 1000000;

	private CanvasFactory $factory;

	public function __construct(?CanvasFactory $factory = null)
	{
		$this->factory = $factory ?? new CanvasFactory();
	}

	/**
	 * Recodes the picture bytes by the profile. Never throws: a failure is a fallback with a reason.
	 *
	 * @param string $bytes
	 * @return CompressionResult
	 */
	public function compress(string $bytes): CompressionResult
	{
		return $this->run($bytes, hrtime(true));
	}

	/**
	 * Recodes the picture file by the profile; the size limit is checked before the file is read.
	 *
	 * @param string $path
	 * @return CompressionResult
	 */
	public function compressFile(string $path): CompressionResult
	{
		$startedAt = hrtime(true);
		$size = is_file($path) ? @filesize($path) : false;
		if ($size === false)
		{
			return $this->fallback(CompressionResult::REASON_DECODE_ERROR, 0, $startedAt);
		}
		if ($size > self::MAX_INPUT_BYTES)
		{
			return $this->fallback(CompressionResult::REASON_INPUT_TOO_BIG, $size, $startedAt);
		}

		$bytes = @file_get_contents($path);
		if ($bytes === false)
		{
			return $this->fallback(CompressionResult::REASON_DECODE_ERROR, $size, $startedAt);
		}

		return $this->run($bytes, $startedAt);
	}

	private function run(string $bytes, int $startedAt): CompressionResult
	{
		$inputBytes = strlen($bytes);
		if ($inputBytes > self::MAX_INPUT_BYTES)
		{
			return $this->fallback(CompressionResult::REASON_INPUT_TOO_BIG, $inputBytes, $startedAt);
		}

		$type = self::detectType($bytes);
		if ($type === null)
		{
			return $this->fallback(CompressionResult::REASON_UNSUPPORTED_FORMAT, $inputBytes, $startedAt);
		}

		$info = @getimagesizefromstring($bytes);
		if (!is_array($info) || (int)$info[0] < 1 || (int)$info[1] < 1)
		{
			return $this->fallback(CompressionResult::REASON_DECODE_ERROR, $inputBytes, $startedAt);
		}
		if ((int)$info[0] * (int)$info[1] > self::MAX_INPUT_PIXELS)
		{
			return $this->fallback(CompressionResult::REASON_INPUT_TOO_BIG, $inputBytes, $startedAt);
		}

		$canvas = null;
		try
		{
			$canvas = $this->factory->create();
			if ($canvas === null || !$canvas->supports($type))
			{
				return $this->fallback(CompressionResult::REASON_NO_ENGINE, $inputBytes, $startedAt);
			}

			return $this->recode($canvas, $bytes, $type, $startedAt);
		}
		catch (\Throwable)
		{
			return $this->fallback(CompressionResult::REASON_DECODE_ERROR, $inputBytes, $startedAt);
		}
		finally
		{
			$canvas?->release();
		}
	}

	private function recode(Canvas $canvas, string $bytes, string $type, int $startedAt): CompressionResult
	{
		$inputBytes = strlen($bytes);
		if (!$canvas->load($bytes, $type))
		{
			return $this->fallback(CompressionResult::REASON_DECODE_ERROR, $inputBytes, $startedAt);
		}

		// scale down before flattening and rotating to keep the memory peak at one full-size bitmap
		$canvas->resizeLongSide(self::LADDER[0][0]);
		$canvas->flattenOnWhite();
		if ($type === Canvas::TYPE_JPEG)
		{
			$canvas->orient(ExifOrientation::read($bytes));
		}

		foreach (self::LADDER as [$longSide, $quality])
		{
			$canvas->resizeLongSide($longSide);
			$width = $canvas->width();
			$height = $canvas->height();
			if (min($width, $height) < self::MIN_SIDE)
			{
				return $this->fallback(CompressionResult::REASON_GEOMETRY, $inputBytes, $startedAt);
			}

			$jpeg = $canvas->encodeJpeg($quality);
			if ($jpeg === '')
			{
				return $this->fallback(CompressionResult::REASON_NO_ENGINE, $inputBytes, $startedAt);
			}
			if (strlen($jpeg) <= self::MAX_OUTPUT)
			{
				return CompressionResult::createCopy(
					$jpeg,
					$width,
					$height,
					$quality,
					$inputBytes,
					self::elapsedMs($startedAt),
				);
			}
		}

		return $this->fallback(CompressionResult::REASON_TOO_LARGE, $inputBytes, $startedAt);
	}

	private static function detectType(string $bytes): ?string
	{
		return match (true)
		{
			str_starts_with($bytes, "\xFF\xD8\xFF") => Canvas::TYPE_JPEG,
			str_starts_with($bytes, "\x89PNG\r\n\x1A\n") => Canvas::TYPE_PNG,
			str_starts_with($bytes, 'GIF87a'), str_starts_with($bytes, 'GIF89a') => Canvas::TYPE_GIF,
			str_starts_with($bytes, 'RIFF') && substr($bytes, 8, 4) === 'WEBP' => Canvas::TYPE_WEBP,
			default => null,
		};
	}

	private function fallback(string $reason, int $inputBytes, int $startedAt): CompressionResult
	{
		return CompressionResult::createFallback($reason, $inputBytes, self::elapsedMs($startedAt));
	}

	private static function elapsedMs(int $startedAt): int
	{
		return (int)round((hrtime(true) - $startedAt) / self::NANOSECONDS_IN_MS);
	}
}
