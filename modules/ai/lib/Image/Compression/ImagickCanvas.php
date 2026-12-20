<?php

declare(strict_types=1);

namespace Bitrix\AI\Image\Compression;

/**
 * Canvas of the Imagick extension.
 */
class ImagickCanvas implements Canvas
{
	/** Pictures with more frames are not decoded at all. */
	public const MAX_FRAMES = 1000;

	private const FORMATS = [
		self::TYPE_JPEG => 'JPEG',
		self::TYPE_PNG => 'PNG',
		self::TYPE_GIF => 'GIF',
		self::TYPE_WEBP => 'WEBP',
	];

	/**
	 * Upper bounds of the Imagick resources while a picture is read, by the name of the resource type;
	 * lower limits of the portal stay. A side is bounded by the pixel limit to keep long narrow pictures.
	 * A pixel cache over the memory and map bounds goes to a file that the disk bound holds for the largest
	 * allowed picture with room to spare. Buffers of the decoders are not counted by Imagick.
	 */
	private const RESOURCE_LIMITS = [
		'AREA' => JpegProfileCompressor::MAX_INPUT_PIXELS,
		'MEMORY' => 268435456,
		'MAP' => 268435456,
		'WIDTH' => JpegProfileCompressor::MAX_INPUT_PIXELS,
		'HEIGHT' => JpegProfileCompressor::MAX_INPUT_PIXELS,
		'DISK' => 1073741824,
	];

	/**
	 * The value an unlimited resource is restored with. The extension passes a limit as a double: "unlimited"
	 * (MagickResourceInfinity, 2^63 - 1) reads as 2^63, and 2^63 or PHP_INT_MAX set back goes over it: ImageMagick
	 * then refuses the resource, a disk pixel cache fails. 2^63 - 1024 is the largest double below 2^63.
	 */
	private const UNLIMITED_RESOURCE = PHP_INT_MAX - 1023;

	private ?\Imagick $image = null;

	public static function isAvailable(): bool
	{
		return class_exists(\Imagick::class) && \Imagick::queryFormats('JPEG') !== [];
	}

	public function supports(string $type): bool
	{
		$format = self::FORMATS[$type] ?? null;

		return $format !== null && \Imagick::queryFormats($format) !== [];
	}

	public function load(string $bytes, string $type): bool
	{
		$this->release();
		if ($bytes === '' || !$this->supports($type))
		{
			return false;
		}

		$format = self::FORMATS[$type];
		$previousLimits = $this->narrowResourceLimits();
		try
		{
			if (!$this->framesFitLimits($bytes, $format))
			{
				return false;
			}
			$image = $this->readFirstFrame($bytes, $format);
		}
		catch (\ImagickException)
		{
			return false;
		}
		finally
		{
			$this->restoreResourceLimits($previousLimits);
		}

		$image->setImagePage(0, 0, 0, 0);
		if ($image->getImageColorspace() === \Imagick::COLORSPACE_CMYK)
		{
			$image->transformImageColorspace(\Imagick::COLORSPACE_SRGB);
		}
		$this->image = $image;

		return true;
	}

	public function width(): int
	{
		return $this->image === null ? 0 : $this->image->getImageWidth();
	}

	public function height(): int
	{
		return $this->image === null ? 0 : $this->image->getImageHeight();
	}

	public function orient(int $exif): void
	{
		if ($this->image === null)
		{
			return;
		}

		// rotateImage() turns clockwise
		$background = new \ImagickPixel('white');
		match ($exif)
		{
			2 => $this->image->flopImage(),
			3 => $this->image->rotateImage($background, 180),
			4 => $this->image->flipImage(),
			5 => $this->image->transposeImage(),
			6 => $this->image->rotateImage($background, 90),
			7 => $this->image->transverseImage(),
			8 => $this->image->rotateImage($background, 270),
			default => null,
		};
		$this->image->setImageOrientation(\Imagick::ORIENTATION_TOPLEFT);
		$this->image->setImagePage(0, 0, 0, 0);
	}

	public function flattenOnWhite(): void
	{
		if ($this->image === null || !$this->image->getImageAlphaChannel())
		{
			return;
		}

		$this->image->setImageBackgroundColor(new \ImagickPixel('white'));
		$flat = $this->image->mergeImageLayers(\Imagick::LAYERMETHOD_FLATTEN);
		$this->image->clear();
		$this->image = $flat;
	}

	public function resizeLongSide(int $px): void
	{
		$width = $this->width();
		$height = $this->height();
		if ($this->image === null || $px < 1 || max($width, $height) <= $px)
		{
			return;
		}

		$scale = $px / max($width, $height);
		$newWidth = $width >= $height ? $px : max(1, (int)round($width * $scale));
		$newHeight = $width >= $height ? max(1, (int)round($height * $scale)) : $px;

		$this->image->resizeImage($newWidth, $newHeight, \Imagick::FILTER_LANCZOS, 1);
	}

	public function encodeJpeg(int $quality): string
	{
		if ($this->image === null)
		{
			return '';
		}

		$this->image->stripImage();
		$this->image->setImageFormat('JPEG');
		$this->image->setImageCompression(\Imagick::COMPRESSION_JPEG);
		$this->image->setImageCompressionQuality($quality);
		$this->image->setInterlaceScheme(\Imagick::INTERLACE_NO);
		$this->image->setOption('jpeg:sampling-factor', '4:2:0');

		return $this->image->getImageBlob();
	}

	public function release(): void
	{
		$this->image?->clear();
		$this->image = null;
	}

	/**
	 * Checks the number of frames and the size of each of them without decoding; stops after MAX_FRAMES + 1.
	 * A GIF frame may be larger than the screen the header check of the compressor sees.
	 *
	 * @throws \ImagickException
	 */
	private function framesFitLimits(string $bytes, string $format): bool
	{
		// The WebP reader decodes every frame of an animation even with a subimage range, a ping included
		if ($format === self::FORMATS[self::TYPE_WEBP] && self::isAnimatedWebp($bytes))
		{
			return false;
		}

		$frames = new \Imagick();
		try
		{
			$frames->setFormat($format);
			// A subimage range in the file name makes ImageMagick stop reading after these frames
			$frames->setFilename('[0-' . self::MAX_FRAMES . ']');
			$frames->pingImageBlob($bytes);

			$count = $frames->getNumberImages();
			if ($count > self::MAX_FRAMES || ($format === self::FORMATS[self::TYPE_WEBP] && $count > 1))
			{
				return false;
			}
			for ($index = 0; $index < $count; $index++)
			{
				$frames->setIteratorIndex($index);
				$width = $frames->getImageWidth();
				$height = $frames->getImageHeight();
				if ($width < 1 || $height < 1 || $width * $height > JpegProfileCompressor::MAX_INPUT_PIXELS)
				{
					return false;
				}
			}

			return true;
		}
		finally
		{
			$frames->clear();
		}
	}

	/**
	 * Reads the animation flag of the extended header, which libwebp takes as the only sign of an animation.
	 */
	private static function isAnimatedWebp(string $bytes): bool
	{
		return substr($bytes, 8, 8) === 'WEBPVP8X' && strlen($bytes) > 20 && (ord($bytes[20]) & 0x02) !== 0;
	}

	/**
	 * @throws \ImagickException
	 */
	private function readFirstFrame(string $bytes, string $format): \Imagick
	{
		$frames = new \Imagick();
		try
		{
			$frames->setFormat($format);
			$frames->setFilename('[0]');
			$frames->readImageBlob($bytes);
			// The read settings are inherited by getImage() and would override the format of the output
			$frames->setFormat('');
			$frames->setFilename('');
			$frames->setFirstIterator();

			return $frames->getImage();
		}
		finally
		{
			$frames->clear();
		}
	}

	/**
	 * Lowers the resource limits of Imagick to RESOURCE_LIMITS.
	 *
	 * @return array<int, int> The limits that were changed, with their previous values.
	 */
	private function narrowResourceLimits(): array
	{
		$previous = [];
		foreach (self::RESOURCE_LIMITS as $name => $limit)
		{
			// The resource types depend on the versions of the extension and ImageMagick
			$constant = \Imagick::class . '::RESOURCETYPE_' . $name;
			if (!defined($constant))
			{
				continue;
			}
			$type = constant($constant);
			$current = \Imagick::getResourceLimit($type);
			if ($current > $limit)
			{
				$previous[$type] = $current >= self::UNLIMITED_RESOURCE ? self::UNLIMITED_RESOURCE : (int)$current;
				\Imagick::setResourceLimit($type, $limit);
			}
		}

		return $previous;
	}

	/**
	 * @param array<int, int> $previous
	 */
	private function restoreResourceLimits(array $previous): void
	{
		foreach ($previous as $type => $limit)
		{
			\Imagick::setResourceLimit($type, $limit);
		}
	}
}
