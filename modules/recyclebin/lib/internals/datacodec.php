<?php

namespace Bitrix\Recyclebin\Internals;

use Bitrix\Main\ArgumentException;
use Bitrix\Main\Config\Option;

/**
 * Codec of the payload stored in b_recyclebin_data.DATA_COMPRESSED: a zlib stream (RFC 1950) of the
 * serialized payload as the owner module wrote it.
 */
final class DataCodec
{
	private const MODULE_ID = 'recyclebin';
	private const OPTION_COMPRESSION = 'data_compression';
	private const COMPRESSION_LEVEL = 6;

	/**
	 * The capacity of the mediumtext DATA the payload used to be limited by: a payload over it is kept in
	 * DATA, a stream unpacking over it is not read. Nothing longer has ever been stored, and the stream
	 * of a payload up to it, incompressible one included, fits into the longblob DATA_COMPRESSED.
	 */
	public const MAX_PAYLOAD_LENGTH = 16 * 1024 * 1024 - 1;

	/**
	 * Whether new rows are written compressed. Reading compressed rows does not depend on it.
	 * It is off until DataCompressionStepper::start() turns it on: an older version of tasks reads DATA itself.
	 */
	public static function isCompressionEnabled(): bool
	{
		return
			function_exists('gzcompress')
			&& Option::get(self::MODULE_ID, self::OPTION_COMPRESSION, 'N') === 'Y';
	}

	/**
	 * Use DataCompressionStepper::start() and stop(): they bind and remove the stepper of legacy rows as well.
	 */
	public static function setCompressionEnabled(bool $isEnabled): void
	{
		Option::set(self::MODULE_ID, self::OPTION_COMPRESSION, $isEnabled ? 'Y' : 'N');
	}

	public static function canEncode(string $payload): bool
	{
		return strlen($payload) <= self::MAX_PAYLOAD_LENGTH;
	}

	/**
	 * @return string|null The stream, null when zlib has failed to make it: the payload then stays uncompressed.
	 *
	 * @throws ArgumentException When the payload is longer than MAX_PAYLOAD_LENGTH, see canEncode().
	 */
	public static function encode(string $payload): ?string
	{
		if (!self::canEncode($payload))
		{
			throw new ArgumentException(
				'The payload is longer than ' . self::MAX_PAYLOAD_LENGTH . ' bytes',
				'payload',
			);
		}

		$compressed = gzcompress($payload, self::COMPRESSION_LEVEL);
		if ($compressed === false)
		{
			AddMessage2Log(
				'Unable to compress the payload of the recycle bin, payload length: ' . strlen($payload),
				self::MODULE_ID,
			);

			return null;
		}

		return $compressed;
	}

	/**
	 * Returns an empty string for a stream that cannot be read or unpacks over MAX_PAYLOAD_LENGTH, so
	 * the owner module gets a payload that unserialize() refuses instead of a fatal.
	 */
	public static function decode(string $compressed): string
	{
		$payload =
			function_exists('gzuncompress')
				? @gzuncompress($compressed, self::MAX_PAYLOAD_LENGTH)
				: false
		;
		// zlib checks the limit by its buffer, so a payload a little longer can still come out
		if ($payload === false || strlen($payload) > self::MAX_PAYLOAD_LENGTH)
		{
			AddMessage2Log(
				'Unable to decompress the payload of the recycle bin, stream length: ' . strlen($compressed),
				self::MODULE_ID,
			);

			return '';
		}

		return $payload;
	}
}
