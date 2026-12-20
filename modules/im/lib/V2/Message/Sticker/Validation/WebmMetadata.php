<?php

declare(strict_types=1);

namespace Bitrix\Im\V2\Message\Sticker\Validation;

class WebmMetadata
{
	public const CODEC_VP8 = 'vp8';
	public const CODEC_VP9 = 'vp9';
	public const CODEC_AV1 = 'av1';

	/**
	 * The timing of a file is told twice: by the numbers its header declares and by the frames its clusters
	 * hold. The declared numbers are optional and are the word of whoever wrote the file; the measured ones
	 * are taken from the very blocks a player follows, so they are there whenever a frame is.
	 *
	 * @param float|null $duration declared length, milliseconds
	 * @param float|null $frameRate declared frame rate, taken from the default duration of a frame
	 * @param int $frameCount video frames found in the clusters
	 * @param float|null $measuredDuration length the frames make, milliseconds; null without a frame
	 * @param float|null $measuredFrameRate rate the frames make; null while there is fewer than two of them
	 * @param int|null $codedWidth largest width the frames of the stream name of themselves; null without a frame
	 * @param int|null $codedHeight largest height the frames of the stream name of themselves; null without a frame
	 * @param float $timecodeTickMs the grain of the timing of the container, milliseconds: the timecodes of
	 *   the frames are whole units of it, so a length measured by them carries the error of one unit
	 */
	public function __construct(
		public readonly ?string $codec,
		public readonly int $width,
		public readonly int $height,
		public readonly ?float $duration,
		public readonly bool $hasAlpha,
		public readonly ?float $frameRate,
		public readonly bool $frameRateIsExact,
		public readonly int $frameCount = 0,
		public readonly ?float $measuredDuration = null,
		public readonly ?float $measuredFrameRate = null,
		public readonly ?int $codedWidth = null,
		public readonly ?int $codedHeight = null,
		public readonly float $timecodeTickMs = 1.0,
	){}
}
