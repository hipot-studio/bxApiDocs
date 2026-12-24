<?php

declare(strict_types=1);

namespace Bitrix\Disk\Document\Vibeoffice\Open;

/** The host open ID comes from the registered send, including for a lost reply. */
final readonly class OpenAttempt
{
	private function __construct(
		public ?array $openConfig,
		public ?OpenSignal $signal,
		public ?string $hostOpenId,
		public ?string $endedReservationId = null,
		public ?array $editorOptions = null,
		public bool $platformResponded = false,
	)
	{
	}

	public static function opened(array $openConfig, string $hostOpenId, ?array $editorOptions = null): self
	{
		return new self($openConfig, null, $hostOpenId, editorOptions: $editorOptions, platformResponded: true);
	}

	/** A verified finalization of this exact reservation, including one the registry stopped before transport. */
	public static function endedReservation(string $id, OpenSignal $signal, bool $sent): self
	{
		return new self(null, $signal, $sent ? $id : null, $id, platformResponded: $sent);
	}

	public static function refused(OpenSignal $signal, ?string $hostOpenId = null, bool $platformResponded = false): self
	{
		return new self(null, $signal, $hostOpenId, platformResponded: $platformResponded || $signal->httpStatus !== null);
	}
}
