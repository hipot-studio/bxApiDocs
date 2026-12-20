<?php

declare(strict_types=1);

namespace Bitrix\AI\Image\Compression;

/**
 * Canvas of the GD extension.
 */
class GdCanvas implements Canvas
{
	private const MARKER_SOS = 0xDA;
	private const MARKER_APP0 = 0xE0;
	private const MARKER_APP15 = 0xEF;
	private const MARKER_COM = 0xFE;

	private ?\GdImage $image = null;
	private bool $hasAlpha = false;

	public static function isAvailable(): bool
	{
		return
			function_exists('imagecreatefromstring')
			&& function_exists('imagecreatetruecolor')
			&& function_exists('imagejpeg')
			&& (imagetypes() & IMG_JPG) !== 0
		;
	}

	public function supports(string $type): bool
	{
		$flag = match ($type)
		{
			self::TYPE_JPEG => IMG_JPG,
			self::TYPE_PNG => IMG_PNG,
			self::TYPE_GIF => IMG_GIF,
			self::TYPE_WEBP => IMG_WEBP,
			default => 0,
		};

		return $flag !== 0 && (imagetypes() & $flag) !== 0;
	}

	public function load(string $bytes, string $type): bool
	{
		$this->release();
		if ($bytes === '' || !$this->supports($type))
		{
			return false;
		}

		// imagecreatefromstring reads only the first frame of a GIF
		$image = @imagecreatefromstring($bytes);
		if (!$image instanceof \GdImage)
		{
			return false;
		}
		if (!imageistruecolor($image) && !imagepalettetotruecolor($image))
		{
			return false;
		}

		$this->image = $image;
		$this->hasAlpha = $type !== self::TYPE_JPEG;
		if ($this->hasAlpha)
		{
			imagealphablending($this->image, false);
			imagesavealpha($this->image, true);
		}

		return true;
	}

	public function width(): int
	{
		return $this->image === null ? 0 : imagesx($this->image);
	}

	public function height(): int
	{
		return $this->image === null ? 0 : imagesy($this->image);
	}

	public function orient(int $exif): void
	{
		if ($this->image === null)
		{
			return;
		}

		// imagerotate() turns counterclockwise: 270 is a clockwise quarter turn
		match ($exif)
		{
			2 => imageflip($this->image, IMG_FLIP_HORIZONTAL),
			3 => $this->rotate(180),
			4 => imageflip($this->image, IMG_FLIP_VERTICAL),
			5 => $this->rotate(270) && imageflip($this->image, IMG_FLIP_HORIZONTAL),
			6 => $this->rotate(270),
			7 => $this->rotate(270) && imageflip($this->image, IMG_FLIP_VERTICAL),
			8 => $this->rotate(90),
			default => null,
		};
	}

	public function flattenOnWhite(): void
	{
		if ($this->image === null || !$this->hasAlpha)
		{
			return;
		}

		$width = $this->width();
		$height = $this->height();
		$flat = $this->createTrueColor($width, $height, false);
		imagefilledrectangle($flat, 0, 0, $width - 1, $height - 1, imagecolorallocate($flat, 255, 255, 255));
		imagealphablending($flat, true);
		imagecopy($flat, $this->image, 0, 0, 0, 0, $width, $height);

		$this->image = $flat;
		$this->hasAlpha = false;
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

		$resized = $this->createTrueColor($newWidth, $newHeight, $this->hasAlpha);
		imagecopyresampled($resized, $this->image, 0, 0, 0, 0, $newWidth, $newHeight, $width, $height);

		$this->image = $resized;
	}

	public function encodeJpeg(int $quality): string
	{
		if ($this->image === null)
		{
			return '';
		}

		imageinterlace($this->image, false);
		ob_start();
		$encoded = imagejpeg($this->image, null, $quality);
		$bytes = (string)ob_get_clean();

		return $encoded ? $this->stripMetadata($bytes) : '';
	}

	public function release(): void
	{
		$this->image = null;
		$this->hasAlpha = false;
	}

	private function rotate(int $angle): bool
	{
		$rotated = imagerotate($this->image, $angle, 0);
		if (!$rotated instanceof \GdImage)
		{
			return false;
		}
		$this->image = $rotated;

		return true;
	}

	private function createTrueColor(int $width, int $height, bool $keepAlpha): \GdImage
	{
		$image = imagecreatetruecolor($width, $height);
		if ($keepAlpha)
		{
			imagealphablending($image, false);
			imagesavealpha($image, true);
		}

		return $image;
	}

	/**
	 * GD writes a "CREATOR: gd-jpeg" comment; keeps only the segments needed to decode the picture.
	 */
	private function stripMetadata(string $jpeg): string
	{
		$length = strlen($jpeg);
		if ($length < 4 || !str_starts_with($jpeg, "\xFF\xD8"))
		{
			return $jpeg;
		}

		$result = "\xFF\xD8";
		$offset = 2;
		while ($offset + 4 <= $length && $jpeg[$offset] === "\xFF")
		{
			$marker = ord($jpeg[$offset + 1]);
			if ($marker === self::MARKER_SOS)
			{
				return $result . substr($jpeg, $offset);
			}

			$segmentLength = unpack('n', $jpeg, $offset + 2)[1];
			$isMetadata =
				$marker === self::MARKER_COM
				|| ($marker > self::MARKER_APP0 && $marker <= self::MARKER_APP15)
			;
			if (!$isMetadata)
			{
				$result .= substr($jpeg, $offset, 2 + $segmentLength);
			}
			$offset += 2 + $segmentLength;
		}

		return $jpeg;
	}
}
