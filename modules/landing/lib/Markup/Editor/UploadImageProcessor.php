<?php

namespace Bitrix\Landing\Markup\Editor;

use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Error;
use Bitrix\Main\File\Image;
use Bitrix\Main\IO;
use Bitrix\Main\Result;

/**
 * Makes the bytes of a picture uploaded in the Retouch fit for storage (ADR 3): downscales it to MAX_SIDE
 * by its larger side, applies the Exif orientation to the pixels and encodes it again in its own format
 * without metadata. The pixels are handled by Bitrix\Main\File\Image with the engine of the portal
 * (main.imageEngine: Gd by default, Imagick when it is set), as the pictures of the sites are, on a temporary
 * file deleted whatever the outcome.
 *
 * The decision is taken by the headers (UploadImageInspector), in order: a GIF, an animated WebP or PNG, a CMYK
 * or YCCK JPEG and a format the engine can not read and write are kept as they are; a picture within MAX_SIDE
 * without metadata is kept byte for byte; over MAX_PIXELS it is refused before decoding; a picture over the
 * maximum size of the engine (maxSize of main.imageEngine) and a picture whose estimate of the memory does not
 * fit in the rest of memory_limit, or in UNLIMITED_MEMORY_BUDGET without the limit, are kept as they are.
 * Imagick also checks a separate native budget against the available ImageMagick heap cache capacity.
 * A failure of any step of the engine keeps the source; a result heavier than a source without metadata keeps
 * the source too, as does a result whose copies do not fit in the memory left when it is about to be read.
 *
 * The engine gets the bytes without Exif, XMP and IPTC and its result is cleaned of them again: Imagick writes
 * back the profiles it has read. Gd of main loses the color key of a gray or truecolor PNG, so such a PNG is not
 * decoded with an engine other than Imagick: it is kept as it is, or without its metadata when it has some.
 */
final class UploadImageProcessor
{
	public const MAX_SIDE = 1920;
	public const QUALITY = 85;
	public const MAX_PIXELS = 50_000_000;
	public const ERROR_TOO_MANY_PIXELS = 'too-many-pixels';
	// the memory a processing may take when memory_limit is -1
	public const UNLIMITED_MEMORY_BUDGET = 512 * 1024 * 1024;

	private const FORMATS = [
		'jpeg' => Image::FORMAT_JPEG,
		'png' => Image::FORMAT_PNG,
		'webp' => Image::FORMAT_WEBP,
	];

	// the functions of GD the engine Gd of main takes to load, resize, rotate, flip and save a picture
	private const GD_FUNCTIONS = [
		'imagecreatetruecolor',
		'imagecopyresampled',
		'imagealphablending',
		'imagesavealpha',
		'imagecolorallocatealpha',
		'imagefilledrectangle',
		'imagerotate',
		'imageflip',
		'imagesx',
		'imagesy',
		'imagedestroy',
	];

	// the bytes of a pixel of a truecolor image of GD and the share of its service structures
	private const PIXEL_BYTES = 4;
	private const DECODE_OVERHEAD = 1.2;
	// the bytes of a pixel GD holds while it reads a PNG: the truecolor image and the rows of libpng, up to
	// 4 bytes a pixel more (8.1 bytes a pixel measured for RGBA and gray with alpha, 7.1 for RGB)
	private const PNG_DECODE_PIXEL_BYTES = 8;
	// the coefficients of the whole frame libjpeg holds for a progressive JPEG out of memory_limit: 2 bytes
	// a sample, 3 bytes a pixel measured for 4:2:0 and 6 for 4:4:4
	private const PROGRESSIVE_COEFFICIENT_BYTES = 6;
	// the strings of the size of the result held at once while it is read and cut of its metadata: the result,
	// and in UploadImageInspector::withoutMetadata() at worst the chunk of a WebP, the kept bytes and their copy
	// with the header, one more for the margin
	private const RESULT_COPIES = 5;
	private const IMAGICK_NATIVE_BUDGET = 512 * 1024 * 1024;
	private const IMAGICK_QUANTA_PER_PIXEL = 8;

	private UploadImageInspector $inspector;

	/** @var \Closure(): list<string>|null */
	private ?\Closure $supportedFormats;

	/** @var \Closure(): ?int */
	private \Closure $availableMemory;

	private ?Image\Engine $engine;

	/**
	 * @param callable(): list<string>|null $supportedFormats The formats ('jpeg'|'png'|'webp') the engine
	 *  reads and writes; by default by the engine: the functions of GD for Gd, the formats of ImageMagick
	 *  for Imagick, all of them for another engine.
	 * @param callable(): ?int|null $availableMemory The bytes of memory left, null without a limit (then
	 *  UNLIMITED_MEMORY_BUDGET is taken); by default memory_limit less memory_get_usage(true).
	 * @param Image\Engine|null $engine The engine of main; by default main.imageEngine of the service
	 *  locator, Gd without it, as Bitrix\Main\File\Image takes it.
	 */
	public function __construct(
		?UploadImageInspector $inspector = null,
		?callable $supportedFormats = null,
		?callable $availableMemory = null,
		?Image\Engine $engine = null,
	)
	{
		$this->inspector = $inspector ?? new UploadImageInspector();
		$this->supportedFormats = $supportedFormats ? \Closure::fromCallable($supportedFormats) : null;
		$this->availableMemory = $availableMemory
			? \Closure::fromCallable($availableMemory)
			: static fn(): ?int => self::detectAvailableMemory();
		$this->engine = $engine;
	}

	/**
	 * @return Result Data: ['bytes' => string, 'changed' => bool]; the only error is ERROR_TOO_MANY_PIXELS
	 *  with customData ['megapixels' => int].
	 */
	public function process(string $bytes, ?int $maxStoredBytes = null): Result
	{
		$facts = $this->inspector->inspect($bytes);
		if ($facts === null || $facts->format === 'gif' || $facts->animated || $facts->cmyk)
		{
			return $this->unchanged($bytes);
		}

		if (max($facts->width, $facts->height) <= self::MAX_SIDE && !$facts->hasMetadata)
		{
			return $this->unchanged($bytes);
		}

		$engine = $this->resolveEngine();
		if ($engine === null || !in_array($facts->format, $this->supportedFormats($engine), true))
		{
			return $this->unchanged($bytes);
		}

		if ($facts->width * $facts->height > self::MAX_PIXELS)
		{
			$megapixels = intdiv(self::MAX_PIXELS, 1_000_000);

			return (new Result())->addError(new Error(
				'The picture is over ' . $megapixels . ' megapixels.',
				self::ERROR_TOO_MANY_PIXELS,
				['megapixels' => $megapixels],
			));
		}

		if ($facts->colorKey && !$engine instanceof Image\Imagick)
		{
			return $this->withoutMetadataOnly($bytes, $facts);
		}

		$available = ($this->availableMemory)() ?? self::UNLIMITED_MEMORY_BUDGET;
		if ($this->estimateMemory($facts, $bytes, $engine) > $available)
		{
			return $this->unchanged($bytes);
		}

		if ($engine instanceof Image\Imagick && !$this->imagickResourcesFit($facts))
		{
			return $this->unchanged($bytes);
		}

		$processed = $this->transform($this->inspector->withoutMetadata($bytes), $facts, $engine);
		if ($processed === null || $processed === '')
		{
			return $this->unchanged($bytes);
		}

		if (!$facts->hasMetadata && strlen($processed) > strlen($bytes))
		{
			return $this->unchanged($bytes);
		}

		// Keep a source that fits the storage limit if processing alone made it too large.
		if ($maxStoredBytes !== null && strlen($bytes) <= $maxStoredBytes && strlen($processed) > $maxStoredBytes)
		{
			return $this->unchanged($bytes);
		}

		return $this->changed($processed);
	}

	/**
	 * A PNG with a color key the engine would make opaque: its pixels are kept, only the metadata is cut when
	 * the orientation does not need the pixels turned.
	 */
	private function withoutMetadataOnly(string $bytes, UploadImageFacts $facts): Result
	{
		if (!$facts->hasMetadata || $facts->orientation !== 1)
		{
			return $this->unchanged($bytes);
		}

		// Allow for the retained bytes, the current chunk and a copy during concatenation.
		$available = ($this->availableMemory)() ?? self::UNLIMITED_MEMORY_BUDGET;
		if (3 * strlen($bytes) > $available)
		{
			return $this->unchanged($bytes);
		}

		$stripped = $this->inspector->withoutMetadata($bytes);

		return $stripped === $bytes ? $this->unchanged($bytes) : $this->changed($stripped);
	}

	/**
	 * For Gd: the decoding of the source with its service structures (and the coefficients of a progressive
	 * JPEG), then either the source and the target of the resize or the target and its rotated copy, and the
	 * strings of the source without metadata, of the result and of the result without metadata. The pixels of
	 * Imagick are accounted for separately from the PHP strings.
	 */
	private function estimateMemory(UploadImageFacts $facts, string $bytes, Image\Engine $engine): int
	{
		$strings = 3 * strlen($bytes);
		if ($engine instanceof Image\Imagick)
		{
			return $strings;
		}

		$pixels = $facts->width * $facts->height;
		$decodePixelBytes = $facts->format === 'png' ? self::PNG_DECODE_PIXEL_BYTES : self::PIXEL_BYTES;
		$decode = (int)ceil($pixels * $decodePixelBytes * self::DECODE_OVERHEAD);
		if ($facts->progressive)
		{
			$decode += $pixels * self::PROGRESSIVE_COEFFICIENT_BYTES;
		}

		return $decode + 2 * self::MAX_SIDE * self::MAX_SIDE * self::PIXEL_BYTES + $strings;
	}

	private function imagickResourcesFit(UploadImageFacts $facts): bool
	{
		try
		{
			$depth = \Imagick::getQuantumDepth()['quantumDepthLong'] ?? 0;
			if (!in_array($depth, [8, 16, 32, 64], true))
			{
				return false;
			}

			$quantumBytes = intdiv($depth, 8);
			if (\Imagick::getHDRIEnabled())
			{
				$quantumBytes = $depth <= 16 ? 4 : 8;
			}

			$sourcePixels = $facts->width * $facts->height;
			$source = new Image\Rectangle($facts->width, $facts->height);
			$target = new Image\Rectangle(self::MAX_SIDE, self::MAX_SIDE);
			$resized = $source->resize($target, Image::RESIZE_PROPORTIONAL);
			$targetPixels = $resized ? $target->getWidth() * $target->getHeight() : $sourcePixels;
			// The separable resize can run in either order, with one source axis and one target axis.
			$intermediatePixels = max($facts->width * $target->getHeight(), $facts->height * $target->getWidth());
			$cachePixels = max(
				2 * $sourcePixels,
				$resized ? $sourcePixels + $intermediatePixels + $targetPixels : $sourcePixels,
				3 * $targetPixels, // Allow working and output copies during orientation and encoding.
			);
			// Eight quanta leave room for auxiliary channels and pixel bookkeeping.
			$estimate = $cachePixels * self::IMAGICK_QUANTA_PER_PIXEL * $quantumBytes;
			if ($facts->progressive)
			{
				$estimate += $sourcePixels * self::PROGRESSIVE_COEFFICIENT_BYTES;
			}

			$resource = \Imagick::RESOURCETYPE_MEMORY;
			$heapAvailable = \Imagick::getResourceLimit($resource) - \Imagick::getResource($resource);

			return $estimate <= min(self::IMAGICK_NATIVE_BUDGET, $heapAvailable);
		}
		catch (\Throwable)
		{
			return false;
		}
	}

	private function transform(string $bytes, UploadImageFacts $facts, Image\Engine $engine): ?string
	{
		$directory = null;
		$image = null;
		try
		{
			$source = \CTempFile::GetFileName('retouch-upload.' . $facts->format);
			$directory = dirname($source);
			$target = $directory . '/result.' . $facts->format;
			if (!IO\File::putFileContents($source, $bytes))
			{
				return null;
			}

			$image = new Image($source);
			$image->setEngine($engine);
			// Imagick would load a stub instead of a picture over maxSize
			if ($image->exceedsMaxSize() || !@$image->load())
			{
				return null;
			}

			if (
				!$this->downscale($image)
				|| !$this->orient($image, $facts->orientation)
				|| !@$image->saveAs($target, self::QUALITY, self::FORMATS[$facts->format])
			)
			{
				return null;
			}

			if (!$this->resultFits((new IO\File($target))->getSize(), strlen($bytes), $facts))
			{
				return null;
			}

			$result = IO\File::getFileContents($target);

			return is_string($result) && $result !== '' ? $this->inspector->withoutMetadata($result) : null;
		}
		catch (\Throwable)
		{
			return null;
		}
		finally
		{
			$image?->clear();
			$this->deleteDirectory($directory);
		}
	}

	/**
	 * The result is read only when its copies fit in the memory left at this moment: a re-encoded picture may be
	 * heavier than the source the estimate counted. A result heavier than a source without metadata would be
	 * dropped anyway (the engine got the source as it is), so it is not read either.
	 */
	private function resultFits(int $resultSize, int $sourceSize, UploadImageFacts $facts): bool
	{
		if ($resultSize <= 0 || (!$facts->hasMetadata && $resultSize > $sourceSize))
		{
			return false;
		}

		$available = ($this->availableMemory)() ?? self::UNLIMITED_MEMORY_BUDGET;

		return $resultSize * self::RESULT_COPIES <= $available;
	}

	/**
	 * The directory of the temporary files of a processing; CTempFile deletes what is left at the end of the hit.
	 */
	private function deleteDirectory(?string $directory): void
	{
		if ($directory === null)
		{
			return;
		}

		try
		{
			IO\Directory::deleteDirectory($directory);
		}
		catch (\Throwable)
		{
		}
	}

	/**
	 * Within MAX_SIDE by the larger side; a picture within it is not enlarged.
	 */
	private function downscale(Image $image): bool
	{
		$source = $image->getDimensions();
		$target = new Image\Rectangle(self::MAX_SIDE, self::MAX_SIDE);
		if (!$source->resize($target, Image::RESIZE_PROPORTIONAL))
		{
			return true;
		}

		return (bool)@$image->resize($source, $target);
	}

	/**
	 * Applies the Exif orientation 1..8 to the pixels: 2 and 4 mirror, 3, 6 and 8 rotate, 5 and 7 rotate
	 * and mirror. Image::autoRotate() is not taken: it does not tell a failed step.
	 */
	private function orient(Image $image, int $orientation): bool
	{
		// the clockwise angle of Image::rotate() and the mirror after it
		[$angle, $mirror] = match ($orientation)
		{
			2 => [0, 'horizontal'],
			3 => [180, null],
			4 => [0, 'vertical'],
			5 => [90, 'horizontal'],
			6 => [90, null],
			7 => [270, 'horizontal'],
			8 => [270, null],
			default => [0, null],
		};

		if ($angle !== 0 && !@$image->rotate($angle))
		{
			return false;
		}

		return match ($mirror)
		{
			'horizontal' => (bool)@$image->flipHorizontal(),
			'vertical' => (bool)@$image->flipVertical(),
			default => true,
		};
	}

	private function unchanged(string $bytes): Result
	{
		return (new Result())->setData(['bytes' => $bytes, 'changed' => false]);
	}

	private function changed(string $bytes): Result
	{
		return (new Result())->setData(['bytes' => $bytes, 'changed' => true]);
	}

	/**
	 * The engine Bitrix\Main\File\Image takes: main.imageEngine of the service locator, Gd without it;
	 * null when the service can not be built.
	 */
	private function resolveEngine(): ?Image\Engine
	{
		if ($this->engine !== null)
		{
			return $this->engine;
		}

		try
		{
			$locator = ServiceLocator::getInstance();
			if (!$locator->has('main.imageEngine'))
			{
				return new Image\Gd();
			}
			$engine = $locator->get('main.imageEngine');

			return $engine instanceof Image\Engine ? $engine : null;
		}
		catch (\Throwable)
		{
			return null;
		}
	}

	/**
	 * @return list<string>
	 */
	private function supportedFormats(Image\Engine $engine): array
	{
		if ($this->supportedFormats !== null)
		{
			return ($this->supportedFormats)();
		}

		if ($engine instanceof Image\Imagick)
		{
			return self::detectImagickFormats();
		}

		if ($engine instanceof Image\Gd)
		{
			return self::detectGdFormats();
		}

		return array_keys(self::FORMATS);
	}

	/**
	 * @return list<string>
	 */
	private static function detectGdFormats(): array
	{
		foreach (self::GD_FUNCTIONS as $function)
		{
			if (!function_exists($function))
			{
				return [];
			}
		}

		$formats = [];
		foreach (array_keys(self::FORMATS) as $format)
		{
			if (function_exists('imagecreatefrom' . $format) && function_exists('image' . $format))
			{
				$formats[] = $format;
			}
		}

		return $formats;
	}

	/**
	 * @return list<string>
	 */
	private static function detectImagickFormats(): array
	{
		if (!class_exists(\Imagick::class))
		{
			return [];
		}

		$formats = [];
		foreach (array_keys(self::FORMATS) as $format)
		{
			try
			{
				if (\Imagick::queryFormats(strtoupper($format)) !== [])
				{
					$formats[] = $format;
				}
			}
			catch (\Throwable)
			{
			}
		}

		return $formats;
	}

	private static function detectAvailableMemory(): ?int
	{
		$limit = @ini_parse_quantity((string)ini_get('memory_limit'));
		if ($limit < 0)
		{
			return null;
		}

		return $limit - memory_get_usage(true);
	}
}
