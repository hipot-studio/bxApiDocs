<?php

declare(strict_types=1);

namespace Bitrix\Disk\Document\Vibeoffice\Open;

enum OpenReason: string
{
	case OpenInProgress = 'open_in_progress';
	case SessionClosing = 'session_closing';
	case FailoverInProgress = 'failover_in_progress';
	case PullTimeout = 'pull_timeout';
	case PullFailed = 'pull_failed';
	case StateUnavailable = 'state_unavailable';
	case SavingInProgress = 'saving_in_progress';
	case RegistryBusy = 'registry_busy';
	case LockTimeout = 'lock_timeout';
	case StateFailed = 'state_failed';
	case TransitionBusy = 'transition_busy';
	case DocumentKeyRetired = 'document_key_retired';
	case OriginalRetirementPending = 'original_retirement_pending';
	case OriginalGenerationRetired = 'original_generation_retired';
	case SaveRecoveryPending = 'save_recovery_pending';
	case SourceChanged = 'source_changed';
	case ResponseLost = 'response_lost';

	case ViewRequested = 'view_requested';
	case EditNotAllowed = 'edit_not_allowed';
	case NoCapacity = 'no_capacity';
	case DocFull = 'doc_full';
	case ObjectLocked = 'object_locked';
	case FiletypeNotEditable = 'filetype_not_editable';
	case UnclassifiedRefusal = 'unclassified_refusal';
	case WaitFuse = 'wait_fuse';
	case ReopenLoop = 'reopen_loop';

	case AccessDenied = 'access_denied';
	case FileMissing = 'file_missing';
	case NoGrant = 'no_grant';
	case FileTooLarge = 'file_too_large';
	case UnsupportedFiletype = 'unsupported_filetype';
	case FiletypeMismatch = 'filetype_mismatch';
	case PortalConnecting = 'portal_connecting';
	case FeatureDisabled = 'feature_disabled';
	case NewSessionsDisabled = 'new_sessions_disabled';
	case PlatformAuth = 'platform_auth';
	case PlatformUnreachable = 'platform_unreachable';
	case EditorUnavailable = 'editor_unavailable';

	case BrowserOffline = 'browser_offline';
	case DiskOpenResponseMissing = 'disk_open_response_missing';
	case DiskOpenResponseInvalid = 'disk_open_response_invalid';
	case EditorNotReady = 'editor_not_ready';
}
