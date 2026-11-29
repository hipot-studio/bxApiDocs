<?php

namespace Bitrix\Sign\Service\Sign\Wizard;

final class DocumentMutationContext
{
	public const KIND_GENERIC = 'generic';
	public const KIND_CONFIGURE = 'configure';
	public const KIND_FILL = 'fill';
	public const KIND_READY = 'ready';
	public const KIND_SIGNING_START = 'signing_start';
	public const KIND_SIGNING = 'signing';
	public const KIND_UPLOAD = 'upload';
	public const KIND_EDITOR = 'editor';
	public const KIND_CHANGE_BLANK = 'change_blank';
	public const KIND_BLOCKS = 'blocks';
	public const KIND_MEMBER = 'member';
	public const KIND_DATE_SIGN_UNTIL = 'date_sign_until';

	public const PHASE_PREPARED = 'prepared';
	public const PHASE_EXTERNAL_PENDING = 'external_pending';
	public const PHASE_EXTERNAL_CONFIGURED = 'external_configured';
	public const PHASE_FILL_PENDING = 'fill_pending';
	public const PHASE_EXTERNAL_FILLED = 'external_filled';
	public const PHASE_LOCAL_FIELDS_COMMITTED = 'local_fields_committed';
	public const PHASE_EXTERNAL_STARTED = 'external_started';
	public const PHASE_EXTERNAL_APPLIED = 'external_applied';
	public const PHASE_LOCAL_STATUS_COMMITTED = 'local_status_committed';
	public const PHASE_STATUS_EFFECTS_DONE = 'status_effects_done';
	public const PHASE_UNKNOWN = 'unknown';
	public const PHASE_LOCAL_COMMITTED = 'local_committed';
	public const PHASE_RECOVERING = 'recovering';
	public const PHASE_MANUAL_PENDING = 'manual_pending';

	private const RECOVERY_PHASES = [
		self::PHASE_RECOVERING,
		self::PHASE_MANUAL_PENDING,
	];

	private const PHASES_BY_KIND = [
		self::KIND_GENERIC => [self::PHASE_PREPARED, self::PHASE_EXTERNAL_PENDING, self::PHASE_UNKNOWN, self::PHASE_LOCAL_COMMITTED],
		self::KIND_CONFIGURE => [self::PHASE_PREPARED, self::PHASE_EXTERNAL_PENDING, self::PHASE_EXTERNAL_CONFIGURED, self::PHASE_UNKNOWN],
		self::KIND_FILL => [self::PHASE_FILL_PENDING, self::PHASE_EXTERNAL_FILLED, self::PHASE_LOCAL_FIELDS_COMMITTED, self::PHASE_UNKNOWN],
		self::KIND_READY => [self::PHASE_LOCAL_STATUS_COMMITTED, self::PHASE_STATUS_EFFECTS_DONE],
		self::KIND_SIGNING_START => [self::PHASE_PREPARED, self::PHASE_EXTERNAL_PENDING, self::PHASE_EXTERNAL_STARTED, self::PHASE_UNKNOWN],
		self::KIND_SIGNING => [self::PHASE_LOCAL_STATUS_COMMITTED, self::PHASE_STATUS_EFFECTS_DONE],
		self::KIND_UPLOAD => [self::PHASE_PREPARED, self::PHASE_EXTERNAL_PENDING, self::PHASE_EXTERNAL_APPLIED, self::PHASE_UNKNOWN, self::PHASE_LOCAL_COMMITTED],
		self::KIND_EDITOR => [self::PHASE_PREPARED, self::PHASE_EXTERNAL_PENDING, self::PHASE_EXTERNAL_APPLIED, self::PHASE_UNKNOWN, self::PHASE_LOCAL_COMMITTED],
		self::KIND_CHANGE_BLANK => [self::PHASE_PREPARED, self::PHASE_EXTERNAL_PENDING, self::PHASE_EXTERNAL_APPLIED, self::PHASE_UNKNOWN, self::PHASE_LOCAL_COMMITTED],
		self::KIND_BLOCKS => [self::PHASE_PREPARED, self::PHASE_EXTERNAL_PENDING, self::PHASE_UNKNOWN, self::PHASE_LOCAL_COMMITTED],
		self::KIND_MEMBER => [self::PHASE_PREPARED, self::PHASE_EXTERNAL_PENDING, self::PHASE_UNKNOWN, self::PHASE_LOCAL_COMMITTED, self::PHASE_STATUS_EFFECTS_DONE],
		self::KIND_DATE_SIGN_UNTIL => [self::PHASE_PREPARED, self::PHASE_EXTERNAL_PENDING, self::PHASE_EXTERNAL_APPLIED, self::PHASE_UNKNOWN, self::PHASE_LOCAL_COMMITTED],
	];

	/** @param array<string, int|string|null> $details */
	public function __construct(
		public readonly int $documentId,
		public readonly string $token,
		public readonly string $kind,
		public readonly string $phase,
		public readonly ?int $wizardOperationId,
		public readonly array $details,
	)
	{
	}

	public static function isKindSupported(string $kind): bool
	{
		return isset(self::PHASES_BY_KIND[$kind]);
	}

	public static function isPhaseAllowed(string $kind, string $phase): bool
	{
		return self::isKindSupported($kind)
			&& (
				in_array($phase, self::PHASES_BY_KIND[$kind], true)
				|| in_array($phase, self::RECOVERY_PHASES, true)
			);
	}

	public static function getInitialPhase(string $kind): ?string
	{
		return match ($kind)
		{
			self::KIND_FILL => self::PHASE_FILL_PENDING,
			self::KIND_READY, self::KIND_SIGNING => self::PHASE_LOCAL_STATUS_COMMITTED,
			self::KIND_SIGNING_START => self::PHASE_EXTERNAL_PENDING,
			default => self::isKindSupported($kind) ? self::PHASE_PREPARED : null,
		};
	}

	public static function canTransition(
		string $currentKind,
		string $currentPhase,
		string $nextKind,
		string $nextPhase,
	): bool
	{
		$transition = "{$currentKind}:{$currentPhase}>{$nextKind}:{$nextPhase}";
		if (
			$currentKind === $nextKind
			&& $nextPhase === self::PHASE_UNKNOWN
			&& self::isPhaseAllowed($currentKind, $currentPhase)
			&& !in_array($currentPhase, [
				self::PHASE_LOCAL_COMMITTED,
				self::PHASE_LOCAL_FIELDS_COMMITTED,
				self::PHASE_LOCAL_STATUS_COMMITTED,
				self::PHASE_STATUS_EFFECTS_DONE,
				self::PHASE_RECOVERING,
				self::PHASE_MANUAL_PENDING,
			], true)
		)
		{
			return true;
		}

		return in_array($transition, [
			self::KIND_CONFIGURE . ':' . self::PHASE_PREPARED . '>' . self::KIND_CONFIGURE . ':' . self::PHASE_EXTERNAL_PENDING,
			self::KIND_CONFIGURE . ':' . self::PHASE_EXTERNAL_PENDING . '>' . self::KIND_CONFIGURE . ':' . self::PHASE_EXTERNAL_CONFIGURED,
			self::KIND_CONFIGURE . ':' . self::PHASE_EXTERNAL_CONFIGURED . '>' . self::KIND_FILL . ':' . self::PHASE_FILL_PENDING,
			self::KIND_FILL . ':' . self::PHASE_FILL_PENDING . '>' . self::KIND_FILL . ':' . self::PHASE_EXTERNAL_FILLED,
			self::KIND_FILL . ':' . self::PHASE_FILL_PENDING . '>' . self::KIND_FILL . ':' . self::PHASE_LOCAL_FIELDS_COMMITTED,
			self::KIND_FILL . ':' . self::PHASE_EXTERNAL_FILLED . '>' . self::KIND_FILL . ':' . self::PHASE_LOCAL_FIELDS_COMMITTED,
			self::KIND_FILL . ':' . self::PHASE_LOCAL_FIELDS_COMMITTED . '>' . self::KIND_READY . ':' . self::PHASE_LOCAL_STATUS_COMMITTED,
			self::KIND_READY . ':' . self::PHASE_LOCAL_STATUS_COMMITTED . '>' . self::KIND_READY . ':' . self::PHASE_STATUS_EFFECTS_DONE,
			self::KIND_FILL . ':' . self::PHASE_LOCAL_FIELDS_COMMITTED . '>' . self::KIND_SIGNING_START . ':' . self::PHASE_EXTERNAL_PENDING,
			self::KIND_SIGNING_START . ':' . self::PHASE_EXTERNAL_PENDING . '>' . self::KIND_SIGNING_START . ':' . self::PHASE_EXTERNAL_STARTED,
			self::KIND_SIGNING_START . ':' . self::PHASE_EXTERNAL_STARTED . '>' . self::KIND_SIGNING . ':' . self::PHASE_LOCAL_STATUS_COMMITTED,
			self::KIND_SIGNING . ':' . self::PHASE_LOCAL_STATUS_COMMITTED . '>' . self::KIND_SIGNING . ':' . self::PHASE_STATUS_EFFECTS_DONE,
		], true) || (
			$currentKind === $nextKind
			&& self::isPhaseAllowed($currentKind, $nextPhase)
			&& in_array($currentKind, [
				self::KIND_GENERIC,
				self::KIND_UPLOAD,
				self::KIND_EDITOR,
				self::KIND_CHANGE_BLANK,
				self::KIND_BLOCKS,
				self::KIND_MEMBER,
				self::KIND_DATE_SIGN_UNTIL,
			], true)
		);
	}
}
