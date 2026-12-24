<?php

declare(strict_types=1);

namespace Bitrix\Disk\Document\Vibeoffice\Webhook;

use Bitrix\Disk\Document\Vibeoffice\Filters\WebhookSignatureCheck;
use Bitrix\Disk\Document\Vibeoffice\SaveRecoveryReference;
use Bitrix\Disk\Document\Vibeoffice\SessionRegistry;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Main\Type\DateTime;

final class WebhookEventPolicy
{
	public const FINALIZATION_SEPARATE = 'separate_event';
	public const FINALIZATION_THIS_EVENT = 'this_event';
	public const FINALIZATION_NONE = 'not_applicable';
	public const FINALIZATION_LEGACY = 'legacy';
	private const CLOSED_FIELDS = [
		'rev', 'reason', 'origin_unknown', 'terminated_sessions', 'retained_sessions', 'session_finalization',
	];
	private const MAX_SESSIONS = 2000;

	/**
	 * Failure codes that describe the delivery itself and not the state of the portal: the same
	 * body decoded again ends the same way, so the platform must stop redelivering it.
	 */
	private const PERMANENT_CODES = [
		'validation',
		'ssrf_blocked',
		'vibeoffice_file_too_large',
		'vibeoffice_lock_order',
		'vibeoffice_registry_failed',
	];

	/** True when no retry of this delivery can end differently. */
	public static function isPermanentFailure(Result $result): bool
	{
		if ($result->isSuccess())
		{
			return false;
		}
		foreach ($result->getErrors() as $error)
		{
			if (!in_array((string)$error->getCode(), self::PERMANENT_CODES, true))
			{
				return false;
			}
		}

		return true;
	}

	/**
	 * The author a saved payload claims for the new version.
	 *
	 * `users[0]` is honoured ONLY when it belongs to a participant of this document; otherwise the
	 * payload could spoof authorship in the version history and the caller's fallback wins. The
	 * participants are iterated lazily, so a payload without a claim costs no lookup.
	 *
	 * @param iterable<int> $participantUserIds
	 */
	public static function resolveVersionAuthorId(array $payload, iterable $participantUserIds, int $fallbackId): int
	{
		$users = $payload['users'] ?? null;
		$candidate = is_array($users) && isset($users[0]) ? (int)$users[0] : 0;
		if ($candidate <= 0)
		{
			return $fallbackId;
		}
		foreach ($participantUserIds as $userId)
		{
			if ((int)$userId === $candidate)
			{
				return $candidate;
			}
		}

		return $fallbackId;
	}

	public static function resolveSharedVersionAuthorId(
		array $payload,
		SessionRegistry $registry,
		int $fallbackId,
	): int
	{
		$users = $payload['users'] ?? null;
		$subject = is_array($users) ? ($users[0] ?? null) : null;
		if (!is_string($subject))
		{
			return $fallbackId;
		}
		$classification = (new self())->classify(WebhookProcessor::EVENT_SAVED, $payload);
		$placement = $classification->getData();
		if (!$classification->isSuccess() || !$placement['identityKnown'])
		{
			return $fallbackId;
		}

		// A save the platform vouches for as one of an earlier room may name a subject whose binding a later
		// room has already closed or moved forward.
		return $registry->resolveActorForPlacement(
			$placement['hostDocKey'], $subject, $placement['editorKey'], $placement['rev'],
			includeLaterPlacements: $placement['newerRoomsContainSnapshot'],
		) ?? $fallbackId;
	}

	public static function getSingleAuditSubject(array $payload): int|string|null
	{
		$users = $payload['users'] ?? null;
		$subject = is_array($users) && count($users) === 1 ? ($users[0] ?? null) : null;

		return is_int($subject) || is_string($subject) ? $subject : null;
	}

	/** @param iterable<int> $participantUserIds */
	public static function resolveAuditParticipantId(array $payload, iterable $participantUserIds): ?int
	{
		$subject = self::getSingleAuditSubject($payload);
		if (is_string($subject))
		{
			if (preg_match('/^[0-9]+$/D', $subject) !== 1 || (string)(int)$subject !== ltrim($subject, '0'))
			{
				return null;
			}
			$subject = (int)$subject;
		}
		if ($subject === null || $subject <= 0)
		{
			return null;
		}
		foreach ($participantUserIds as $userId)
		{
			if ($userId === $subject)
			{
				return $subject;
			}
		}

		return null;
	}

	public function classify(string $event, array $payload): Result
	{
		$key = $payload['host_doc_key'] ?? null;
		if (!is_string($key) || $key === '' || strlen($key) > 128)
		{
			return $this->invalid('Invalid host_doc_key.');
		}
		if (array_key_exists('origin_unknown', $payload) && !is_bool($payload['origin_unknown']))
		{
			return $this->invalid('Invalid origin_unknown.');
		}
		if (array_key_exists('restored', $payload) && !is_bool($payload['restored']))
		{
			return $this->invalid('Invalid restored flag.');
		}
		$occurredAt = null;
		if (($payload['occurred_at'] ?? null) !== null)
		{
			$occurredAt = $this->occurredAt($payload['occurred_at']);
			if (!$occurredAt)
			{
				return $this->invalid('Invalid occurred_at.');
			}
		}

		$legacy = match ($event)
		{
			WebhookProcessor::EVENT_SESSION_CLOSED => !$this->hasAny($payload, self::CLOSED_FIELDS),
			WebhookProcessor::EVENT_SAVED => !$this->hasAny($payload, ['session_finalization', 'origin_unknown']),
			default => !array_key_exists('origin_unknown', $payload),
		};
		$editorKey = $payload['editor_key'] ?? null;
		$rev = $payload['rev'] ?? null;
		if ($editorKey !== null && (!is_string($editorKey) || strlen($editorKey) > 255))
		{
			return $this->invalid('Invalid editor_key.');
		}
		if ($rev !== null && (!is_int($rev) || $rev < 0 || $rev > 2_147_483_647))
		{
			return $this->invalid('Invalid revision.');
		}

		$data = [
			'hostDocKey' => $key,
			'legacy' => $legacy,
			'identityKnown' => !($payload['origin_unknown'] ?? false) && $editorKey !== null
				&& $editorKey !== '' && $rev !== null,
			'editorKey' => $editorKey,
			'rev' => $rev,
			'snapshotSeq' => null,
			'finalization' => self::FINALIZATION_NONE,
			// "There was nothing to restore": a known fact and not a lost identity. The platform
			// omits `origin_unknown` instead of sending it as false, so the `restored` flag is the
			// only sound discriminator of the empty key. An origin the platform does call unknown
			// still wins over it: no verdict about the placement can be made of such a body. Without
			// the frozen moment of the event there is no cut-off for a late delivery either, and the
			// branch stays as it was.
			'placementAbsent' => $event === WebhookProcessor::EVENT_FAILOVER
				&& ($payload['restored'] ?? null) === false
				&& !($payload['origin_unknown'] ?? false)
				&& ($editorKey === null || $editorKey === '')
				&& $occurredAt !== null,
			'occurredAt' => $occurredAt,
		];

		return match ($event)
		{
			WebhookProcessor::EVENT_SAVED => $this->saved($payload, $data),
			WebhookProcessor::EVENT_SESSION_CLOSED => $this->closed($payload, $data),
			default => (new Result())->setData($data),
		};
	}

	private function saved(array $payload, array $data): Result
	{
		$source = $payload['source'] ?? 'save';
		if (!is_string($source))
		{
			return $this->invalid('Invalid saved source.');
		}
		$source = strtolower($source);
		$seq = $payload['snapshot_seq'] ?? null;
		if ($seq !== null && (!is_int($seq) || $seq <= 0))
		{
			return $this->invalid('Invalid snapshot sequence.');
		}
		$data['source'] = $source;
		$data['snapshotSeq'] = $seq;
		// The platform states that every newer room of the document was built from this snapshot or a later one.
		$data['newerRoomsContainSnapshot'] = ($payload['newer_rooms_contain_snapshot_v1'] ?? null) === true;
		if ($data['legacy'])
		{
			$data['finalization'] = in_array($source, ['save', 'forgotten'], true)
				? self::FINALIZATION_LEGACY : self::FINALIZATION_NONE;
		}
		else
		{
			$finalization = $payload['session_finalization'] ?? null;
			if (!in_array($finalization, [
				self::FINALIZATION_SEPARATE,
				self::FINALIZATION_THIS_EVENT,
				self::FINALIZATION_NONE,
			], true))
			{
				return $this->invalid('Invalid session_finalization.');
			}
			$data['finalization'] = $finalization;
			$data['identityKnown'] = $data['identityKnown'] && $seq !== null;
		}

		if (array_key_exists('save_recovery_id', $payload) && (
			$data['legacy'] || !$data['identityKnown'] || $source !== 'save'
			|| $data['finalization'] === self::FINALIZATION_NONE
			|| SaveRecoveryReference::fromWebhook(1, $payload) === null
		))
		{
			return $this->invalid('Invalid save recovery reference.');
		}

		return (new Result())->setData($data);
	}

	public static function isNonFinalForgotten(array $payload): bool
	{
		return ($payload['source'] ?? null) === 'forgotten'
			&& ($payload['session_finalization'] ?? null) === self::FINALIZATION_NONE;
	}

	private function closed(array $payload, array $data): Result
	{
		$data['terminated'] = [];
		$data['retained'] = [];
		$data['finalSave'] = null;
		$hasFinalSave = array_key_exists('final_save_delivery_id', $payload)
			|| array_key_exists('final_save_snapshot_seq', $payload)
			|| array_key_exists('final_save_session_ids', $payload)
		;
		if ($data['legacy'])
		{
			return $hasFinalSave
				? $this->invalid('A final save reference requires an addressed close.')
				: (new Result())->setData($data);
		}

		foreach (['terminated_sessions' => 'terminated', 'retained_sessions' => 'retained'] as $field => $target)
		{
			if (!array_key_exists($field, $payload) || $payload[$field] === null)
			{
				$data['identityKnown'] = false;
				continue;
			}
			$uuids = $this->uuids($payload[$field]);
			if ($uuids === null)
			{
				return $this->invalid('Invalid closed session list.');
			}
			$data[$target] = $uuids;
		}
		if (array_intersect($data['terminated'], $data['retained']))
		{
			return $this->invalid('Closed session lists overlap.');
		}

		if ($hasFinalSave)
		{
			$deliveryId = $payload['final_save_delivery_id'] ?? null;
			$snapshotSeq = $payload['final_save_snapshot_seq'] ?? null;
			$sessionIds = $this->uuids($payload['final_save_session_ids'] ?? null);
			if (
				!$data['identityKnown']
				|| ($payload['reason'] ?? null) !== 'saved'
				|| !is_int($deliveryId) || $deliveryId <= 0
				|| !is_int($snapshotSeq) || $snapshotSeq <= 0
				|| !$sessionIds || array_diff($sessionIds, $data['terminated'])
			)
			{
				return $this->invalid('Invalid final save reference.');
			}
			$data['finalSave'] = [
				'deliveryId' => $deliveryId,
				'snapshotSeq' => $snapshotSeq,
				'editorKey' => $data['editorKey'],
				'sessionIds' => $sessionIds,
			];
		}

		return (new Result())->setData($data);
	}

	private function uuids(mixed $values): ?array
	{
		if (!is_array($values) || !array_is_list($values) || count($values) > self::MAX_SESSIONS)
		{
			return null;
		}
		$result = [];
		foreach ($values as $uuid)
		{
			if (!is_string($uuid)
				|| preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/Di', $uuid) !== 1)
			{
				return null;
			}
			$uuid = strtolower($uuid);
			$result[$uuid] = $uuid;
		}

		return array_values($result);
	}

	/**
	 * The moment the platform froze when it queued the delivery. It does not move between the
	 * attempts of one event, which is what makes it usable as a cut-off for a late delivery.
	 *
	 * A moment ahead of now is not a frozen past: it would let the cut-off cover the rows of a
	 * placement opened after the event, which is exactly what the cut-off exists to spare. The
	 * bound is the window the signed transport already allows the platform clock to drift by
	 * ({@see WebhookSignatureCheck::MAX_SKEW}) - a wider drift never gets past the signature
	 * either - and beyond it the value is rejected like any other malformed one.
	 */
	private function occurredAt(mixed $value): ?DateTime
	{
		if (!is_string($value)
			|| preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d+)?(Z|[+-]\d{2}:\d{2})$/Di', $value) !== 1)
		{
			return null;
		}
		$timestamp = strtotime($value);
		if ($timestamp === false || $timestamp > time() + WebhookSignatureCheck::MAX_SKEW)
		{
			return null;
		}

		return DateTime::createFromTimestamp($timestamp);
	}

	private function hasAny(array $payload, array $keys): bool
	{
		foreach ($keys as $key)
		{
			if (array_key_exists($key, $payload))
			{
				return true;
			}
		}

		return false;
	}

	private function invalid(string $message): Result
	{
		return (new Result())->addError(new Error($message, 'validation'));
	}
}
