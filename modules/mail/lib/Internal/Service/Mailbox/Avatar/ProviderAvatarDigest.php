<?php

declare(strict_types=1);

namespace Bitrix\Mail\Internal\Service\Mailbox\Avatar;

/**
 * The digest of a processed portrait that answers about the image, not about the moment it was written:
 * ImageMagick puts the time of the file into every PNG it saves, GD writes no such chunks. The chunks of time
 * and text are left out, so a PNG without them keeps the digest of its bytes and the stored digests stay valid.
 */
final class ProviderAvatarDigest
{
	private const SIGNATURE = "\x89PNG\r\n\x1A\n";

	private const VOLATILE_CHUNKS = ['tIME', 'tEXt', 'zTXt', 'iTXt'];

	public static function of(string $content): string
	{
		return hash('sha256', self::withoutVolatileChunks($content));
	}

	/** Bytes that are no whole PNG are taken as they are. */
	private static function withoutVolatileChunks(string $content): string
	{
		if (!str_starts_with($content, self::SIGNATURE))
		{
			return $content;
		}

		$kept = self::SIGNATURE;
		$length = strlen($content);
		$offset = strlen(self::SIGNATURE);
		while ($offset < $length)
		{
			// Length, type and CRC frame the data of every chunk.
			if ($length - $offset < 12)
			{
				return $content;
			}
			$chunkLength = 12 + unpack('N', $content, $offset)[1];
			if ($chunkLength > $length - $offset)
			{
				return $content;
			}
			if (!in_array(substr($content, $offset + 4, 4), self::VOLATILE_CHUNKS, true))
			{
				$kept .= substr($content, $offset, $chunkLength);
			}
			$offset += $chunkLength;
		}

		return $kept;
	}
}
