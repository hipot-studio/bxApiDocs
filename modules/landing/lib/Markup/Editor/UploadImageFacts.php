<?php

namespace Bitrix\Landing\Markup\Editor;

/**
 * What the headers of an uploaded picture tell without decoding its pixels (UploadImageInspector).
 */
final class UploadImageFacts
{
	/**
	 * @param string $format 'jpeg'|'png'|'webp'|'gif'
	 * @param int $orientation the Exif orientation 1..8, 1 without Exif
	 * @param bool $animated a WebP with frames or a PNG with an acTL chunk before its pixels (APNG)
	 * @param bool $hasMetadata Exif, XMP or IPTC; true as well for a JPEG whose segments can not be walked
	 *  to its pixels, since the metadata may be past the broken one
	 * @param bool $cmyk a JPEG of 4 channels: CMYK or YCCK
	 * @param bool $progressive a JPEG of a progressive frame (SOF2, SOF6, SOF10, SOF14)
	 * @param bool $hasTransparency a PNG with an alpha channel or a tRNS chunk, or whose IHDR can not be read;
	 *  false for the other formats
	 * @param bool $colorKey a gray or truecolor PNG with a tRNS chunk: one color of it is transparent
	 */
	public function __construct(
		public readonly string $format,
		public readonly int $width,
		public readonly int $height,
		public readonly bool $animated,
		public readonly bool $hasMetadata,
		public readonly int $orientation,
		public readonly bool $cmyk,
		public readonly bool $progressive = false,
		public readonly bool $hasTransparency = false,
		public readonly bool $colorKey = false,
	)
	{
	}
}
