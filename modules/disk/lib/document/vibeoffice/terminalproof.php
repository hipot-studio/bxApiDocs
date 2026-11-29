<?php

declare(strict_types=1);

namespace Bitrix\Disk\Document\Vibeoffice;

use Bitrix\Disk\Document\Vibeoffice\Webhook\SignatureStatus;

final class TerminalProof
{
	public const RECEIPT_FIELDS = [
		'SNAPSHOT_SEQ', 'RESULT_OBJECT_ID', 'RESULT_VERSION_ID', 'RESULT_CONTENT_VERSION',
		'CONTENT_SHA256', 'DELIVERY_ID', 'SOURCE',
	];

	public static function fromSaved(array $state, array $placement, int $deliveryId, array $receipt): array
	{
		return self::create('saved', $state, $placement, $deliveryId) + [
			'receipt' => array_intersect_key($receipt, array_flip(self::RECEIPT_FIELDS)),
		];
	}

	public static function fromNotModified(array $state, array $placement, int $deliveryId): array
	{
		return self::create('notmodified', $state, $placement, $deliveryId);
	}

	public static function forReopenFromHost(array $state, array $placement, int $deliveryId): array
	{
		return self::create('reopen_from_host', $state, $placement, $deliveryId);
	}

	public static function fromRetiredAbsence(array $state, string $authority, string $platformId): array
	{
		return [
			'schemaVersion' => 1,
			'kind' => 'retired_absent',
			'hostDocKey' => $state['HOST_DOC_KEY'],
			'stateId' => (int)$state['ID'],
			'objectId' => (int)$state['OBJECT_ID'],
			'namespace' => (string)$state['NAMESPACE'],
			'authority' => $authority,
			'platformInstanceId' => $platformId,
		];
	}

	public static function matchesRetiredAbsenceState(array $proof, array $state): bool
	{
		$authority = $proof['authority'] ?? null;
		$platformId = $proof['platformInstanceId'] ?? null;

		return is_string($authority) && preg_match('/^[a-f0-9]{64}$/D', $authority) === 1
			&& SignatureStatus::isPlatformInstanceId($platformId)
			&& $proof === self::fromRetiredAbsence($state, $authority, $platformId);
	}

	public static function fromHistoricalConfirmation(
		array $state,
		string $authority,
		int $userId,
		array $deliveryIds,
	): array
	{
		return [
			'schemaVersion' => 2,
			'kind' => 'historical_confirmation',
			'hostDocKey' => $state['HOST_DOC_KEY'],
			'objectId' => (int)$state['OBJECT_ID'],
			'namespace' => (string)$state['NAMESPACE'],
			'generation' => (string)$state['CONTENT_GENERATION'],
			'authority' => $authority,
			'confirmedBy' => $userId,
			'deliveryIds' => $deliveryIds,
		];
	}

	public static function validRetainedDeliveryIds(mixed $ids): bool
	{
		if (!is_array($ids) || !array_is_list($ids))
		{
			return false;
		}
		foreach ($ids as $id)
		{
			if (!is_int($id) || $id <= 0)
			{
				return false;
			}
		}

		return true;
	}

	public static function matchesState(array $proof, array $state): bool
	{
		return in_array($proof['kind'] ?? null, ['saved', 'notmodified'], true)
			&& self::hasDeliveryId($proof)
			&& self::matchesPlacementAndBaseline($proof, $state);
	}

	/** This permission authorizes the transition only and proves no content outcome. */
	public static function matchesReopenFromHost(array $proof, array $state): bool
	{
		return ($proof['kind'] ?? null) === 'reopen_from_host'
			&& !array_key_exists('receipt', $proof)
			&& self::hasDeliveryId($proof)
			&& self::matchesPlacementAndBaseline($proof, $state);
	}

	public static function matchesHistoricalConfirmation(array $proof, array $state): bool
	{
		$authority = $proof['authority'] ?? null;
		$userId = $proof['confirmedBy'] ?? null;
		$ids = $proof['deliveryIds'] ?? null;

		return (int)($state['EDIT_FENCE_STATE'] ?? 0) === 2
			&& is_string($authority) && preg_match('/^[a-f0-9]{64}$/D', $authority) === 1
			&& is_int($userId) && $userId >= 0 && self::validRetainedDeliveryIds($ids)
			&& $proof === self::fromHistoricalConfirmation($state, $authority, $userId, $ids);
	}

	private static function hasDeliveryId(array $proof): bool
	{
		return is_int($proof['deliveryId'] ?? null) && $proof['deliveryId'] > 0;
	}

	private static function matchesPlacementAndBaseline(array $proof, array $state): bool
	{
		return ($proof['schemaVersion'] ?? null) === 1
			&& ($proof['hostDocKey'] ?? null) === $state['HOST_DOC_KEY']
			&& is_string($proof['editorKey'] ?? null) && $proof['editorKey'] !== ''
			&& is_int($proof['rev'] ?? null) && $proof['rev'] >= 0
			&& ($proof['baseline'] ?? null) === self::baseline($state);
	}

	/** Verify the exact persisted receipt without producing another terminal proof. */
	public static function matchesReceipt(array $proof, array $state, DocumentStateRepository $repository): bool
	{
		if ($proof['kind'] === 'notmodified')
		{
			return !array_key_exists('receipt', $proof);
		}
		$receipt = $proof['receipt'] ?? null;
		if (!is_array($receipt) || count($receipt) !== count(TerminalProof::RECEIPT_FIELDS)
			|| (int)($receipt['SNAPSHOT_SEQ'] ?? 0) <= 0 || (int)($receipt['RESULT_OBJECT_ID'] ?? 0) <= 0)
		{
			return false;
		}
		$stored = $repository->getSnapshot($state['HOST_DOC_KEY'], (int)$receipt['SNAPSHOT_SEQ']);
		if (!$stored || array_intersect_key($stored, array_flip(TerminalProof::RECEIPT_FIELDS)) !== $receipt)
		{
			return false;
		}
		$objectId = (int)$receipt['RESULT_OBJECT_ID'];

		return ($objectId === (int)$state['OBJECT_ID'] && (int)$receipt['RESULT_VERSION_ID'] > 0)
			|| ((int)$state['CONFLICTED'] === 1 && $objectId === (int)$state['CONFLICT_OBJECT_ID']);
	}

	private static function create(string $kind, array $state, array $placement, ?int $deliveryId = null): array
	{
		return [
			'schemaVersion' => 1,
			'kind' => $kind,
			'hostDocKey' => $state['HOST_DOC_KEY'],
			'editorKey' => $placement['editorKey'],
			'rev' => $placement['rev'],
			'baseline' => self::baseline($state),
		] + ($deliveryId === null ? [] : ['deliveryId' => $deliveryId]);
	}

	private static function baseline(array $state): array
	{
		return [
			'fileId' => (int)$state['EXPECTED_FILE_ID'],
			'contentVersion' => (int)$state['EXPECTED_CONTENT_VERSION'],
			'etag' => (string)$state['EXPECTED_ETAG'],
		];
	}
}
