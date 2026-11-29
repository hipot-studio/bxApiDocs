<?php

declare(strict_types=1);

namespace Bitrix\Disk\Document\Vibeoffice;

final class SaveRecoveryReference
{
	public const COPY_RECORD_KIND = 'save_recovery_copy';

	private function __construct(
		public readonly int $deliveryId,
		public readonly int $snapshotSeq,
		public readonly string $editorKey,
		public readonly int $rev,
		public readonly string $verdictId,
	)
	{
	}

	public static function fromArray(mixed $data): ?self
	{
		if (!is_array($data)
			|| !is_int($data['delivery_id'] ?? null) || $data['delivery_id'] <= 0
			|| !is_int($data['snapshot_seq'] ?? null) || $data['snapshot_seq'] <= 0
			|| !is_string($data['editor_key'] ?? null) || $data['editor_key'] === '' || strlen($data['editor_key']) > 128
			|| !is_int($data['rev'] ?? null) || $data['rev'] <= 0 || $data['rev'] > 2_147_483_647
			|| !is_string($data['verdict_id'] ?? null) || preg_match('/^[a-f0-9]{64}$/D', $data['verdict_id']) !== 1)
		{
			return null;
		}

		return new self($data['delivery_id'], $data['snapshot_seq'], $data['editor_key'], $data['rev'], $data['verdict_id']);
	}

	public static function fromWebhook(int $deliveryId, array $payload): ?self
	{
		return self::fromArray([
			'delivery_id' => $deliveryId,
			'snapshot_seq' => $payload['snapshot_seq'] ?? null,
			'editor_key' => $payload['editor_key'] ?? null,
			'rev' => $payload['rev'] ?? null,
			'verdict_id' => $payload['save_recovery_id'] ?? null,
		]);
	}

	public function toArray(): array
	{
		return [
			'delivery_id' => $this->deliveryId,
			'snapshot_seq' => $this->snapshotSeq,
			'editor_key' => $this->editorKey,
			'rev' => $this->rev,
			'verdict_id' => $this->verdictId,
		];
	}

	public function placement(): array
	{
		return ['editorKey' => $this->editorKey, 'rev' => $this->rev];
	}

	public static function readCopyReceipt(mixed $data): ?array
	{
		$reference = self::fromArray($data);
		if ($reference === null
			|| !is_int($data['original_object_id'] ?? null) || $data['original_object_id'] <= 0
			|| !is_int($data['object_id'] ?? null) || $data['object_id'] <= 0
			|| $data['object_id'] === $data['original_object_id']
			|| !is_int($data['content_version'] ?? null) || $data['content_version'] <= 0
			|| !array_key_exists('version_id', $data)
			|| ($data['version_id'] !== null && (!is_int($data['version_id']) || $data['version_id'] <= 0))
			|| !is_string($data['content_sha256'] ?? null)
			|| preg_match('/^[a-f0-9]{64}$/D', $data['content_sha256']) !== 1)
		{
			return null;
		}

		return $reference->toArray() + [
			'original_object_id' => $data['original_object_id'],
			'object_id' => $data['object_id'],
			'content_version' => $data['content_version'],
			'version_id' => $data['version_id'],
			'content_sha256' => $data['content_sha256'],
		];
	}

	public static function readCopyRecord(array $state): ?array
	{
		$raw = $state['TERMINAL_PROOF'] ?? null;
		if (!is_string($raw) || !str_contains($raw, self::COPY_RECORD_KIND))
		{
			return null;
		}
		$record = json_decode($raw, true);
		$receipt = self::readCopyReceipt($record['receipt'] ?? null);
		if (($record['kind'] ?? null) !== self::COPY_RECORD_KIND || $receipt === null
			|| $receipt['original_object_id'] !== (int)$state['OBJECT_ID']
			|| ($record['generation'] ?? null) !== $state['CONTENT_GENERATION']
			|| ($record['namespace'] ?? null) !== $state['NAMESPACE']
			|| !is_int($record['fileId'] ?? null) || $record['fileId'] <= 0
			|| !is_int($record['ownerId'] ?? null) || $record['ownerId'] <= 0)
		{
			return null;
		}
		if (array_key_exists('refusedForcesaveIds', $record))
		{
			$ids = $record['refusedForcesaveIds'];
			if (!TerminalProof::validRetainedDeliveryIds($ids) || $ids === []
				|| in_array($receipt['delivery_id'], $ids, true) || count(array_unique($ids)) !== count($ids))
			{
				return null;
			}
		}

		return $record;
	}
}
