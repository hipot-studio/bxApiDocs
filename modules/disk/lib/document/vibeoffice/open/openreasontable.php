<?php

declare(strict_types=1);

namespace Bitrix\Disk\Document\Vibeoffice\Open;

final class OpenReasonTable
{
	public static function classify(OpenSignal $signal, bool $requestedEdit, bool $onOverflowKey = false): OpenDecision
	{
		$reason = $signal->hostReason ?? self::resolvePlatformReason($signal);

		return match ($reason)
		{
			OpenReason::DocFull => $onOverflowKey
				? new OpenDecision(OpenOutcome::Stub, $reason, StubKind::DocumentFull)
				: new OpenDecision(OpenOutcome::View, $reason),
			OpenReason::NoCapacity => $requestedEdit
				? new OpenDecision(OpenOutcome::View, $reason)
				: new OpenDecision(OpenOutcome::Stub, OpenReason::EditorUnavailable, StubKind::Outage),
			OpenReason::SavingInProgress, OpenReason::SaveRecoveryPending => !$requestedEdit && !$onOverflowKey
				? new OpenDecision(OpenOutcome::View, $reason)
				: self::wait($reason, $signal->retryAfterSec),
			OpenReason::OpenInProgress, OpenReason::SessionClosing, OpenReason::FailoverInProgress,
			OpenReason::PullTimeout, OpenReason::PullFailed, OpenReason::StateUnavailable, OpenReason::RegistryBusy,
			OpenReason::LockTimeout, OpenReason::StateFailed, OpenReason::TransitionBusy, OpenReason::DocumentKeyRetired,
			OpenReason::OriginalRetirementPending, OpenReason::OriginalGenerationRetired, OpenReason::SourceChanged,
			OpenReason::ResponseLost => self::wait($reason, $signal->retryAfterSec),
			OpenReason::ObjectLocked => new OpenDecision(OpenOutcome::View, $reason),
			OpenReason::ViewRequested, OpenReason::EditNotAllowed, OpenReason::FiletypeNotEditable =>
				new OpenDecision(OpenOutcome::View, $reason, viewPermanent: true),
			OpenReason::UnclassifiedRefusal => new OpenDecision(
				OpenOutcome::View,
				$reason,
				defect: OpenDefect::UnclassifiedRefusal,
			),
			OpenReason::WaitFuse => new OpenDecision(OpenOutcome::View, $reason, defect: OpenDefect::WaitFuse),
			OpenReason::ReopenLoop => new OpenDecision(OpenOutcome::View, $reason, defect: OpenDefect::ReopenLoop),
			OpenReason::AccessDenied, OpenReason::FileMissing, OpenReason::NoGrant =>
				new OpenDecision(OpenOutcome::Stub, $reason, StubKind::NoAccess),
			OpenReason::FileTooLarge, OpenReason::UnsupportedFiletype, OpenReason::FiletypeMismatch =>
				new OpenDecision(OpenOutcome::Stub, $reason, StubKind::CannotOpen),
			OpenReason::PortalConnecting, OpenReason::FeatureDisabled, OpenReason::NewSessionsDisabled,
			OpenReason::PlatformAuth => new OpenDecision(OpenOutcome::Stub, $reason, StubKind::EditorUnavailable),
			OpenReason::PlatformUnreachable, OpenReason::EditorUnavailable,
			OpenReason::BrowserOffline, OpenReason::DiskOpenResponseMissing, OpenReason::DiskOpenResponseInvalid,
			OpenReason::EditorNotReady =>
				new OpenDecision(OpenOutcome::Stub, $reason, StubKind::Outage),
		};
	}

	/** Converts a refused final view into a terminal response with an allowlisted reason. */
	public static function classifyFinalViewRefusal(OpenSignal $signal, OpenDecision $decision): OpenDecision
	{
		$kind = $decision->stubKind ?? StubKind::Outage;
		$reason = self::resolveKnownPlatformReason($signal)
			?? ($kind === StubKind::Outage ? OpenReason::EditorUnavailable : $decision->reason)
		;

		return new OpenDecision(OpenOutcome::Stub, $reason, $kind, OpenDefect::WaitFuse);
	}

	private static function resolvePlatformReason(OpenSignal $signal): OpenReason
	{
		return self::resolveKnownPlatformReason($signal) ?? match ($signal->httpStatus)
		{
			401 => OpenReason::PlatformAuth,
			403 => OpenReason::AccessDenied,
			502 => OpenReason::PullFailed,
			default => OpenReason::UnclassifiedRefusal,
		};
	}

	private static function resolveKnownPlatformReason(OpenSignal $signal): ?OpenReason
	{
		return match ([$signal->httpStatus, $signal->platformCode])
		{
			[409, 'save_refused'] => OpenReason::SaveRecoveryPending,
			[409, 'doc_full'] => OpenReason::DocFull,
			[409, 'open_in_progress'] => OpenReason::OpenInProgress,
			[409, 'session_closing'] => OpenReason::SessionClosing,
			[409, 'failover_in_progress'] => OpenReason::FailoverInProgress,
			[409, 'saving_in_progress'] => OpenReason::SavingInProgress,
			[410, 'document_key_retired'] => OpenReason::DocumentKeyRetired,
			[403, 'no_grant'] => OpenReason::NoGrant,
			[413, 'file_too_large'] => OpenReason::FileTooLarge,
			[422, 'filetype_not_editable'] => OpenReason::FiletypeNotEditable,
			[422, 'unsupported_filetype'] => $signal->platformReason === 'filetype_mismatch'
				? OpenReason::FiletypeMismatch
				: OpenReason::UnsupportedFiletype,
			[502, 'pull_failed'] => OpenReason::PullFailed,
			[504, 'pull_timeout'] => OpenReason::PullTimeout,
			[503, 'state_unavailable'] => OpenReason::StateUnavailable,
			[503, 'no_capacity'] => OpenReason::NoCapacity,
			[423, 'new_sessions_disabled'] => OpenReason::NewSessionsDisabled,
			default => null,
		};
	}

	private static function wait(OpenReason $reason, ?int $retryAfterSec): OpenDecision
	{
		$delaySec = $retryAfterSec !== null && $retryAfterSec >= 1 && $retryAfterSec <= 5 ? $retryAfterSec : 2;

		return new OpenDecision(
			OpenOutcome::Wait,
			$reason,
			retryAfterMs: $delaySec * 1000,
		);
	}
}
