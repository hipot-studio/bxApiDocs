<?php

declare(strict_types=1);

namespace Bitrix\Disk\Document\Vibeoffice\Webhook;

use Bitrix\Disk\Document\Vibeoffice\ConflictCopyService;
use Bitrix\Disk\Document\Vibeoffice\MissingDocumentCopy;
use Bitrix\Main\Error;

final class DeliveryFailure
{
	private const TRANSIENT_REASONS = [
		'download_failed',
		'vibeoffice_state_failed',
		'vibeoffice_saved_hash_failed',
		'lock_timeout',
		'vibeoffice_lock_timeout',
		'vibeoffice_notification_queue',
		'vibeoffice_delivery_failed',
		'delivery_marker_failed',
		'saved_delivery_stage_marker_failed',
		MissingDocumentCopy::ERROR_PRESERVATION_FAILED,
		'staged_file_missing',
		'stage_file_failed',
		'version_write_failed',
	];

	private const EVENTS_BY_REASON = [
		'owner_missing' => 'owner_access',
		'quota_exceeded' => 'quota',
		ConflictCopyService::ERROR_QUOTA => 'quota',
		'older_save_in_trash' => 'file_restored',
		'file_in_trash_undeferred' => 'file_restored',
		'vibeoffice_save_recovery_mismatch' => 'open',
		'vibeoffice_terminal_proof_busy' => 'older_save',
	];

	private const UNRECOGNIZED_REASONS = [
		'scope_unwritable', 'origin_unknown', 'scope_unknown', 'vibeoffice_registry_busy',
		'validation', 'unknown_failure', 'vibeoffice_saved_not_applied', 'placement_conflict',
		'vibeoffice_document_not_found',
	];

	/** @param Error[] $errors The primary error is the one the sender reads. */
	public static function fromErrors(array $errors): ?array
	{
		$error = reset($errors);
		if (!$error instanceof Error)
		{
			return null;
		}

		$code = $error->getCode();
		$data = $error->getCustomData();
		$detail = is_array($data) ? ($data['reasonCode'] ?? null) : null;
		foreach ([$code, $detail] as $reason)
		{
			if (!is_string($reason))
			{
				continue;
			}
			if (isset(self::EVENTS_BY_REASON[$reason]))
			{
				return ['kind' => 'after_event', 'reason' => $reason, 'event' => self::EVENTS_BY_REASON[$reason]];
			}
			if (in_array($reason, self::TRANSIENT_REASONS, true))
			{
				return ['kind' => 'transient', 'reason' => $reason, 'event' => null];
			}
		}

		foreach ([$detail, $code] as $reason)
		{
			if (in_array($reason, self::UNRECOGNIZED_REASONS, true))
			{
				return ['kind' => 'unrecognized', 'reason' => $reason, 'event' => null];
			}
		}

		return ['kind' => 'unrecognized', 'reason' => 'unknown_failure', 'event' => null];
	}

	public static function isKnownReason(mixed $reason): bool
	{
		return is_string($reason) && (
			isset(self::EVENTS_BY_REASON[$reason])
			|| in_array($reason, self::TRANSIENT_REASONS, true)
			|| in_array($reason, self::UNRECOGNIZED_REASONS, true)
		);
	}
}
