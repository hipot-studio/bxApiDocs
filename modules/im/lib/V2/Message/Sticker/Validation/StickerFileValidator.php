<?php

declare(strict_types=1);

namespace Bitrix\Im\V2\Message\Sticker\Validation;

use Bitrix\Im\V2\Message\Sticker\StickerError;
use Bitrix\Im\V2\Message\Sticker\StickerType;
use Bitrix\Im\V2\Result;

/**
 * Decides whether a file may become a sticker, judging by its content only.
 *
 * The two kinds of file are judged to different depths. A raster held whole is decoded, so a file cut
 * short or damaged behind its header is refused - and a format the GD of the portal has no decoder for
 * is no format of a raster on that portal, as nothing of it could be proved. An animation is judged by
 * its structure alone: the container, the codec, the sides, the timing, the weight, the alpha channel
 * and the header of every frame - the body of a frame is never decoded, as that takes a VP9 decoder
 * the server does not carry. A frame with a sound header and a damaged body passes, and the clients
 * answer for it: a stream the player cannot decode leaves the surface on the still frame of the sticker.
 */
class StickerFileValidator
{
	/**
	 * Weight is the only limit that differs by kind of file. An animation is held to the weight of the
	 * requirements it came with, a raster keeps the weight it had before animated stickers existed.
	 */
	public const MAX_ANIMATED_FILE_SIZE = 262144;
	public const MAX_IMAGE_FILE_SIZE = 512000;

	public const MAX_SIDE = 512;
	public const MAX_DURATION = 3000;
	public const MAX_FRAME_RATE = 30;

	/**
	 * An extended webp names in the flags of its header what it carries, and animation is one of the
	 * things it may name. The flags are the first byte of the VP8X chunk, and that chunk comes right
	 * after the twelve bytes of the container header when it is there at all.
	 */
	private const WEBP_EXTENDED_CHUNK = 'VP8X';
	private const WEBP_EXTENDED_CHUNK_OFFSET = 12;
	private const WEBP_FLAGS_OFFSET = 20;
	private const WEBP_ANIMATION_FLAG = 0x02;

	/** Declared frame durations use whole nanoseconds, so a nominal 30 fps can land slightly above 30. */
	private const FRAME_RATE_PRECISION = 2;

	private WebmParser $webmParser;

	public function __construct(?WebmParser $webmParser = null)
	{
		$this->webmParser = $webmParser ?? new WebmParser();
	}

	/**
	 * Validates a sticker file against the format and the limits of its kind.
	 *
	 * @param string $content head of the file, up to WebmParser::MAX_READ_LENGTH bytes
	 * @param int $fileSize size of the whole file in bytes
	 * @return Result result of a recognised file holds its type
	 */
	public function validate(string $content, int $fileSize): Result
	{
		// the declaration is read before the body: content that never claimed to be WebM is not walked through
		if ($this->webmParser->isWebmContainer($content))
		{
			// the weight is judged before the body as well: the head holds a file within the weight as a whole,
			// while a heavier one is cut off by it and would be refused as unreadable rather than as heavy
			if ($fileSize > self::MAX_ANIMATED_FILE_SIZE)
			{
				return (new Result())->addError(new StickerError(StickerError::FILE_LIMIT_EXCEEDED));
			}

			$metadata = $this->webmParser->parse($content);
			if ($metadata === null)
			{
				return (new Result())->addError(new StickerError(StickerError::BROKEN_FILE));
			}

			return $this->validateAnimated($metadata);
		}

		return $this->validateImage($content, $fileSize, self::MAX_IMAGE_FILE_SIZE);
	}

	/**
	 * Validates the still frame that stands in for an animated sticker. The frame is not a sticker
	 * itself: it keeps the format, the sides and the single frame of a picture, but its weight is
	 * left to the upload channel, because a client able to encode the frame in png only cannot fit
	 * the weight of a sticker.
	 *
	 * @param string $content head of the file
	 * @param int $fileSize size of the whole file in bytes
	 * @return Result result of a recognised frame holds its type
	 */
	public function validatePreviewFrame(string $content, int $fileSize): Result
	{
		return $this->validateImage($content, $fileSize, null);
	}

	private function validateAnimated(WebmMetadata $metadata): Result
	{
		$result = new Result();

		if ($metadata->codec !== WebmMetadata::CODEC_VP9 || !$metadata->hasAlpha)
		{
			return $result->addError(new StickerError(StickerError::WRONG_VIDEO_CODEC));
		}

		// an animation is its frames: a container holding none has nothing to play and no timing to judge
		if ($metadata->frameCount === 0)
		{
			return $result->addError(new StickerError(StickerError::BROKEN_FILE));
		}

		if (
			$this->exceedsSide($metadata->width, $metadata->height)
			|| $this->exceedsCodedSide($metadata)
			|| $this->exceedsTiming($metadata)
		)
		{
			return $result->addError(new StickerError(StickerError::FILE_LIMIT_EXCEEDED));
		}

		return $result->setResult(['type' => StickerType::Webm]);
	}

	/**
	 * The header of a raster is read first and answers for the format and the sides; the weight is judged
	 * next, when the kind of file is held to one; and the body is decoded last, as it is the heaviest of
	 * the readings and a file already refused is not worth it.
	 *
	 * @param int|null $maxFileSize weight the file is held to, null for a frame the channel weighs itself
	 */
	private function validateImage(string $content, int $fileSize, ?int $maxFileSize): Result
	{
		$result = new Result();
		if (!function_exists('getimagesizefromstring'))
		{
			return $result->addError(new StickerError(StickerError::WRONG_FILE_FORMAT));
		}

		// diagnostics of a damaged or empty raster are the answer itself: such content is not a sticker
		$imageInfo = @getimagesizefromstring($content);
		$imageType = $imageInfo === false ? 0 : (int)$imageInfo[2];
		if ($imageInfo === false || !in_array($imageType, [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true))
		{
			return $result->addError(new StickerError(StickerError::WRONG_FILE_FORMAT));
		}

		// a raster is one frame: the reading of a picture tells the format and the sides but never the
		// count of frames, and an animated webp taken for a picture plays wherever a picture is drawn -
		// in a quote, on a still surface, in a tile out of sight - past every gate the animation has
		if ($imageType === IMAGETYPE_WEBP && $this->isAnimatedWebp($content))
		{
			return $result->addError(new StickerError(StickerError::WRONG_FILE_FORMAT));
		}

		$width = (int)$imageInfo[0];
		$height = (int)$imageInfo[1];

		if ($this->exceedsSide($width, $height))
		{
			return $result->addError(new StickerError(StickerError::FILE_LIMIT_EXCEEDED));
		}

		if ($maxFileSize !== null && $fileSize > $maxFileSize)
		{
			return $result->addError(new StickerError(StickerError::FILE_LIMIT_EXCEEDED));
		}

		if (!$this->isWhole($content, $fileSize, $imageType))
		{
			return $result->addError(new StickerError(StickerError::BROKEN_FILE));
		}

		return $result->setResult(['type' => StickerType::Image]);
	}

	/**
	 * Whether the raster is whole. A format the GD of the portal decodes is proved by decoding it; one
	 * it has no decoder for is proved by its container, the way an animation is - the portal carries no
	 * VP9 decoder either and judges a webm by its structure alone.
	 *
	 * The portal took webp before animated stickers existed, and libwebp is not in every build of GD:
	 * requiring a decoder would refuse the stickers of every box built without it.
	 */
	private function isWhole(string $content, int $fileSize, int $imageType): bool
	{
		if (self::isDecodableFormat($imageType))
		{
			return $this->isDecodable($content, $fileSize);
		}

		return $imageType === IMAGETYPE_WEBP && $this->isWholeWebpContainer($content, $fileSize);
	}

	/**
	 * Whether the webp container holds the weight it names. The header of a RIFF file carries the length
	 * of everything behind it, so a file cut short names more than it has - the very damage the decoder
	 * would have found. The head of the file is enough for the reading, so a file read by its head alone
	 * is judged as well as a whole one.
	 */
	private function isWholeWebpContainer(string $content, int $fileSize): bool
	{
		if (strlen($content) < self::WEBP_EXTENDED_CHUNK_OFFSET)
		{
			return false;
		}

		$declared = unpack('V', substr($content, 4, 4));

		return $declared !== false && ((int)$declared[1] + 8) === $fileSize;
	}

	/**
	 * Whether the portal takes a raster of the format at all. A raster is proved whole by decoding it,
	 * and a format the GD of the portal has no decoder for could be proved nothing: such a file is not
	 * a raster the portal can answer for, whatever its header says.
	 *
	 * The answer is public because a client picking the format of a frame it is about to send needs the
	 * very same one: asked beforehand, it sends a format this portal reads instead of one it refuses.
	 */
	public static function isDecodableFormat(int $imageType): bool
	{
		if (!function_exists('imagetypes'))
		{
			return false;
		}

		$decoder = match ($imageType)
		{
			IMAGETYPE_JPEG => IMG_JPG,
			IMAGETYPE_PNG => IMG_PNG,
			IMAGETYPE_WEBP => IMG_WEBP,
			default => 0,
		};

		return $decoder !== 0 && (imagetypes() & $decoder) !== 0;
	}

	/**
	 * Whether the raster decodes as a whole. The header of a picture says nothing of the bytes behind it,
	 * and a file cut short or damaged there is drawn broken wherever a picture is drawn, so the file is
	 * decoded to prove it whole. The sides were held to the limit already, so the decoding is bounded.
	 *
	 * One reading stays with the header alone: a file heavier than the head that was read of it cannot
	 * be decoded from the head, and a sticker of such a weight is refused before this point anyway.
	 */
	private function isDecodable(string $content, int $fileSize): bool
	{
		if (strlen($content) < $fileSize)
		{
			return true;
		}

		$image = @imagecreatefromstring($content);
		if ($image === false)
		{
			return false;
		}

		imagedestroy($image);

		return true;
	}

	/**
	 * Whether a webp declares itself an animation. Only the extended form of the format may carry more
	 * than one frame, and it says so in its flags: a plain lossy or lossless webp is a single picture
	 * by the shape of the file itself, and so is an extended one that names an alpha channel alone.
	 */
	private function isAnimatedWebp(string $content): bool
	{
		if (substr($content, self::WEBP_EXTENDED_CHUNK_OFFSET, 4) !== self::WEBP_EXTENDED_CHUNK)
		{
			return false;
		}

		return isset($content[self::WEBP_FLAGS_OFFSET])
			&& (ord($content[self::WEBP_FLAGS_OFFSET]) & self::WEBP_ANIMATION_FLAG) !== 0
		;
	}

	/**
	 * A side the container declares as zero or as a negative number is not a side within the limit:
	 * the sides of a sticker are its own, and a file that does not name them is refused as any other
	 * file past the limits.
	 */
	private function exceedsSide(int $width, int $height): bool
	{
		return min($width, $height) < 1 || max($width, $height) > self::MAX_SIDE;
	}

	/**
	 * The sides a decoder works at are written in the stream, and a container may declare any sides over it:
	 * both words of the file are held to the limit, as they are for the timing.
	 */
	private function exceedsCodedSide(WebmMetadata $metadata): bool
	{
		return $metadata->codedWidth !== null
			&& $this->exceedsSide($metadata->codedWidth, (int)$metadata->codedHeight)
		;
	}

	/**
	 * Both words of the file are held to the limits: the length and the rate its header declares, and the
	 * ones its frames make. Neither covers the other, so a declaration under the limit does not let frames
	 * over it through, and a header that declares nothing leaves the frames alone to answer.
	 */
	private function exceedsTiming(WebmMetadata $metadata): bool
	{
		if ($metadata->duration !== null && $metadata->duration > self::MAX_DURATION)
		{
			return true;
		}

		// the length the frames make is measured on whole units of the scale of the container, so it carries
		// the error of one unit: a file of exactly the limit is not refused for the rounding of its own
		// timecodes, which is why the frames are given the grain of the container back - and never more than
		// the millisecond the clients measure the very same length in
		$grain = min($metadata->timecodeTickMs, 1.0);
		if ($metadata->measuredDuration !== null && $metadata->measuredDuration - $grain > self::MAX_DURATION)
		{
			return true;
		}

		$declaredFrameRate = $metadata->frameRateIsExact ? $metadata->frameRate : null;
		if ($declaredFrameRate !== null && round($declaredFrameRate, self::FRAME_RATE_PRECISION) > self::MAX_FRAME_RATE)
		{
			return true;
		}

		if ($metadata->measuredFrameRate !== null && $metadata->frameCount > 1)
		{
			// First and last block timecodes can round in opposite directions by one tick in total.
			$intervals = $metadata->frameCount - 1;
			$spanMs = $intervals * 1000 / $metadata->measuredFrameRate;
			$minSpanMs = $intervals * 1000 / self::MAX_FRAME_RATE;
			if ($spanMs + $metadata->timecodeTickMs < $minSpanMs)
			{
				return true;
			}
		}

		return false;
	}
}
