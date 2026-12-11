<?php

namespace Bitrix\BIConnector\Integration\Superset\Integrator\Dto;

/**
 * A picture of a chart rendered by Superset.
 */
final class ChartImage
{
	/**
	 * The only type of picture Superset renders; any other type is not taken, so that the picture never
	 * reaches a browser as markup.
	 */
	public const CONTENT_TYPE_PNG = 'image/png';

	/**
	 * @param string $image Base64 of the picture, as received.
	 */
	public function __construct(
		public string $image,
		public string $contentType,
		public int $width,
		public int $height,
		public float $pixelRatio,
		public string $rendererVersion,
	)
	{}

	/**
	 * Builds the picture of the answer data; null when the data carries no picture or a picture not of PNG.
	 */
	public static function tryFromData(mixed $data): ?self
	{
		$image = is_array($data) ? ($data['image'] ?? null) : null;
		if (!is_string($image) || $image === '')
		{
			return null;
		}

		if (($data['contentType'] ?? null) !== self::CONTENT_TYPE_PNG)
		{
			return null;
		}

		return new self(
			image: $image,
			contentType: self::CONTENT_TYPE_PNG,
			width: (int)self::readNumber($data, 'width'),
			height: (int)self::readNumber($data, 'height'),
			pixelRatio: (float)self::readNumber($data, 'pixelRatio'),
			rendererVersion: self::readString($data, 'rendererVersion'),
		);
	}

	private static function readString(array $data, string $key): string
	{
		$value = $data[$key] ?? '';

		return is_scalar($value) ? (string)$value : '';
	}

	private static function readNumber(array $data, string $key): int|float
	{
		$value = $data[$key] ?? 0;

		return is_numeric($value) ? $value + 0 : 0;
	}
}
