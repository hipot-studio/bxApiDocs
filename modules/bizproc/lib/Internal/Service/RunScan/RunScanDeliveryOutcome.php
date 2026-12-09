<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\RunScan;

final class RunScanDeliveryOutcome
{
	public const STARTED = 'started';
	public const NOT_STARTED = 'not_started';
	public const EXCLUDED = 'excluded';
	public const REFUSED = 'refused';
	public const FAILED = 'failed';
	/** The mark of the episode was taken by another pass. */
	public const CLOSED = 'closed';
	public const SKIP_FLAG_OFF = 'flag_off';
	public const SKIP_NO_SUBSCRIBERS = 'no_subscribers';

	private const STATUSES = [
		self::STARTED,
		self::NOT_STARTED,
		self::EXCLUDED,
		self::REFUSED,
		self::FAILED,
		self::CLOSED,
		self::SKIP_FLAG_OFF,
		self::SKIP_NO_SUBSCRIBERS,
	];

	/**
	 * @param string|null $code code of the base: of the refusal, the exclusion or the error
	 */
	public function __construct(
		public readonly string $status,
		public readonly ?string $code = null,
	)
	{
		if (!in_array($status, self::STATUSES, true))
		{
			throw new \InvalidArgumentException("Unknown run scan delivery outcome: {$status}");
		}
	}

	public static function started(): self
	{
		return new self(self::STARTED);
	}

	public static function notStarted(?string $code = null): self
	{
		return new self(self::NOT_STARTED, $code);
	}

	public static function excluded(string $code): self
	{
		return new self(self::EXCLUDED, $code);
	}

	public static function refused(string $code): self
	{
		return new self(self::REFUSED, $code);
	}

	public static function failed(?string $code = null): self
	{
		return new self(self::FAILED, $code);
	}

	public static function closed(): self
	{
		return new self(self::CLOSED);
	}

	public static function skipFlagOff(): self
	{
		return new self(self::SKIP_FLAG_OFF);
	}

	public static function skipNoSubscribers(): self
	{
		return new self(self::SKIP_NO_SUBSCRIBERS);
	}

	public function isStarted(): bool
	{
		return $this->status === self::STARTED;
	}

	public function isRetryable(): bool
	{
		return $this->status === self::NOT_STARTED || $this->status === self::FAILED;
	}

	public function isSkipped(): bool
	{
		return $this->status === self::SKIP_FLAG_OFF || $this->status === self::SKIP_NO_SUBSCRIBERS;
	}
}
