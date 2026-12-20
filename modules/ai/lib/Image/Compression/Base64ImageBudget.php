<?php

declare(strict_types=1);

namespace Bitrix\AI\Image\Compression;

use Bitrix\AI\Image\ImageReference;
use Bitrix\Main\Config\Option;

/**
 * Fits base64 pictures of a VL request into the budget: the sum of base64 lengths, without the data: prefix.
 * Url and Disk pictures are not counted. Over the budget history pictures go first, from the oldest message;
 * pictures of the current message are never dropped.
 */
final class Base64ImageBudget
{
	public const OPTION_NAME = 'vl_image_base64_budget';
	public const DEFAULT_LIMIT = 4194304;

	/**
	 * Returns the budget from the module option; a value that is not a positive integer gives the default.
	 *
	 * @return int
	 */
	public function getLimit(): int
	{
		$value = (string)Option::get('ai', self::OPTION_NAME, (string)self::DEFAULT_LIMIT);
		if (preg_match('/^[0-9]+$/D', $value) !== 1 || (int)$value <= 0)
		{
			return self::DEFAULT_LIMIT;
		}

		return (int)$value;
	}

	/**
	 * @param array<int, ImageReference[]> $history Pictures of every history message, oldest message first.
	 * @param ImageReference[] $current Pictures of the current message.
	 * @param int $limit Budget in base64 bytes; a sum equal to it fits.
	 * @return array{
	 *     history: array<int, ImageReference[]>,
	 *     current: ImageReference[],
	 *     dropped: int,
	 *     droppedBytes: int,
	 * }|null Null when the pictures of the current message alone do not fit.
	 */
	public function fit(array $history, array $current, int $limit): ?array
	{
		$total = self::countBytes($current);
		if ($total > $limit)
		{
			return null;
		}

		foreach ($history as $images)
		{
			$total += self::countBytes($images);
		}

		$dropped = 0;
		$droppedBytes = 0;
		$fitted = [];
		foreach ($history as $key => $images)
		{
			$kept = [];
			foreach ($images as $image)
			{
				$bytes = self::bytesOf($image);
				if ($bytes > 0 && $total > $limit)
				{
					$total -= $bytes;
					$dropped++;
					$droppedBytes += $bytes;

					continue;
				}
				$kept[] = $image;
			}
			$fitted[$key] = $kept;
		}

		return [
			'history' => $fitted,
			'current' => array_values($current),
			'dropped' => $dropped,
			'droppedBytes' => $droppedBytes,
		];
	}

	/**
	 * @param ImageReference[] $images
	 * @return int
	 */
	public static function countBytes(array $images): int
	{
		$bytes = 0;
		foreach ($images as $image)
		{
			$bytes += self::bytesOf($image);
		}

		return $bytes;
	}

	private static function bytesOf(ImageReference $image): int
	{
		return strlen((string)$image->getBase64Data());
	}
}
