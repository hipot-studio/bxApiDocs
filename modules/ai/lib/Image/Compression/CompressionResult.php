<?php

declare(strict_types=1);

namespace Bitrix\AI\Image\Compression;

/**
 * Outcome of the jpeg-v1 profile: a JPEG copy or a fallback to the original with a reason.
 */
final readonly class CompressionResult
{
	public const OUTCOME_COPY = 'copy';
	public const OUTCOME_FALLBACK = 'fallback';

	public const REASON_UNSUPPORTED_FORMAT = 'unsupported_format';
	public const REASON_INPUT_TOO_BIG = 'input_too_big';
	public const REASON_DECODE_ERROR = 'decode_error';
	public const REASON_NO_ENGINE = 'no_engine';
	public const REASON_GEOMETRY = 'geometry';
	public const REASON_TOO_LARGE = 'too_large';

	/**
	 * @param string $outcome One of OUTCOME_* constants.
	 * @param string|null $reason One of REASON_* constants for a fallback, null for a copy.
	 * @param string|null $jpeg Bytes of the copy.
	 * @param int|null $width Width of the copy.
	 * @param int|null $height Height of the copy.
	 * @param int|null $quality JPEG quality of the copy.
	 * @param int $inputBytes Size of the original.
	 * @param int $outputBytes Size of the copy, 0 for a fallback.
	 * @param int $durationMs Time spent on the picture.
	 */
	public function __construct(
		public string $outcome,
		public ?string $reason,
		public ?string $jpeg,
		public ?int $width,
		public ?int $height,
		public ?int $quality,
		public int $inputBytes,
		public int $outputBytes,
		public int $durationMs,
	)
	{
	}

	public static function createCopy(
		string $jpeg,
		int $width,
		int $height,
		int $quality,
		int $inputBytes,
		int $durationMs,
	): self
	{
		return new self(
			outcome: self::OUTCOME_COPY,
			reason: null,
			jpeg: $jpeg,
			width: $width,
			height: $height,
			quality: $quality,
			inputBytes: $inputBytes,
			outputBytes: strlen($jpeg),
			durationMs: $durationMs,
		);
	}

	public static function createFallback(string $reason, int $inputBytes, int $durationMs): self
	{
		return new self(
			outcome: self::OUTCOME_FALLBACK,
			reason: $reason,
			jpeg: null,
			width: null,
			height: null,
			quality: null,
			inputBytes: $inputBytes,
			outputBytes: 0,
			durationMs: $durationMs,
		);
	}

	public function isCopy(): bool
	{
		return $this->outcome === self::OUTCOME_COPY;
	}
}
