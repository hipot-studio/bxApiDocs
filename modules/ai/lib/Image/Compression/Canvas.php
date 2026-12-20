<?php

declare(strict_types=1);

namespace Bitrix\AI\Image\Compression;

/**
 * A single raster picture of an image engine, narrowed to what the jpeg-v1 profile needs.
 */
interface Canvas
{
	public const TYPE_JPEG = 'image/jpeg';
	public const TYPE_PNG = 'image/png';
	public const TYPE_GIF = 'image/gif';
	public const TYPE_WEBP = 'image/webp';

	/**
	 * Returns true if the engine extension is loaded and can write JPEG.
	 *
	 * @return bool
	 */
	public static function isAvailable(): bool;

	/**
	 * Returns true if the engine can decode pictures of the type (one of TYPE_* constants).
	 *
	 * @param string $type
	 * @return bool
	 */
	public function supports(string $type): bool;

	/**
	 * Decodes the bytes; a GIF gives its first frame. Returns false if the bytes cannot be decoded.
	 *
	 * @param string $bytes
	 * @param string $type One of TYPE_* constants.
	 * @return bool
	 */
	public function load(string $bytes, string $type): bool;

	public function width(): int;

	public function height(): int;

	/**
	 * Applies the EXIF orientation (1-8) so that the picture is upright; 1 and unknown values change nothing.
	 *
	 * @param int $exif
	 * @return void
	 */
	public function orient(int $exif): void;

	/**
	 * Puts the picture on an opaque white background.
	 *
	 * @return void
	 */
	public function flattenOnWhite(): void;

	/**
	 * Scales the picture down proportionally so that its long side is not over $px; never scales up.
	 *
	 * @param int $px
	 * @return void
	 */
	public function resizeLongSide(int $px): void;

	/**
	 * Encodes the picture as a baseline JPEG without EXIF, ICC profiles and comments.
	 *
	 * @param int $quality
	 * @return string
	 */
	public function encodeJpeg(int $quality): string;

	/**
	 * Frees the decoded picture.
	 *
	 * @return void
	 */
	public function release(): void;
}
