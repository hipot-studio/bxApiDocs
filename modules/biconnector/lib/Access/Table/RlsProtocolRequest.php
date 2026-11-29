<?php

namespace Bitrix\BIConnector\Access\Table;

/**
 * The fields of the row rules protocol in the body of a BI Builder request: the capability of the plugin
 * and the fingerprint it expects for the table.
 *
 * The protocol is a contract with the Trino plugin, so the reading is strict: only a JSON integer is a version,
 * and anything but a string or null as a fingerprint is a fingerprint that matches nothing.
 */
final class RlsProtocolRequest
{
	public const VERSION = 1;

	private const KEY_VERSION = 'row_rules';
	private const KEY_FINGERPRINT = 'row_fp';

	private function __construct(
		private readonly int $version,
		private readonly ?string $expectedFingerprint,
	)
	{
	}

	/**
	 * Reads the fields and takes them out of the input, so they reach neither the query log nor a source.
	 *
	 * @param mixed $input Decoded request body; left as it is when it is not an array.
	 */
	public static function fromInput(mixed &$input): self
	{
		if (!is_array($input))
		{
			return new self(0, null);
		}

		$version = $input[self::KEY_VERSION] ?? null;
		$fingerprint = $input[self::KEY_FINGERPRINT] ?? null;
		unset($input[self::KEY_VERSION], $input[self::KEY_FINGERPRINT]);

		return new self(
			is_int($version) && $version >= 1 ? $version : 0,
			$fingerprint === null || is_string($fingerprint) ? $fingerprint : '',
		);
	}

	/**
	 * @return int The version the plugin declared, 0 when it declared none.
	 */
	public function getVersion(): int
	{
		return $this->version;
	}

	public function isCapable(): bool
	{
		return $this->version >= self::VERSION;
	}

	/**
	 * @return string|null Null means "expected without restrictions"; an empty string matches no fingerprint.
	 */
	public function getExpectedFingerprint(): ?string
	{
		return $this->expectedFingerprint;
	}
}
