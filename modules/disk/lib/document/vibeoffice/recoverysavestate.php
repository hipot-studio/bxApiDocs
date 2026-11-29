<?php

declare(strict_types=1);

namespace Bitrix\Disk\Document\Vibeoffice;

use Bitrix\Disk\Document\Models\DocumentSession;
use Bitrix\Disk\Document\Vibeoffice\Models\PlatformSessionTable;
use Bitrix\Disk\Document\Vibeoffice\Models\SavedSnapshotTable;
use Bitrix\Disk\Document\Vibeoffice\Webhook\DeliveryTable;
use Bitrix\Disk\Document\Vibeoffice\Webhook\WebhookProcessor;
use Bitrix\Disk\Internals\FileTable;
use Bitrix\Disk\Internals\VersionTable;
use Bitrix\Main\Application;
use Bitrix\Main\ORM\Fields\Relations\Reference;

final class RecoverySaveState
{
	/** @param \Closure(?int): bool $canAccess Checks access in the opening of the matched platform session. */
	public function resolve(
		DocumentSession $session,
		string $platformSessionId,
		\Closure $canAccess,
		?string $editorKey = null,
	): ?array
	{
		$file = $session->getFile();
		if (!$file || $file->isDeleted())
		{
			return null;
		}
		$key = HostDocumentKey::resolve($session);
		$objectId = (int)$file->getRealObjectId();
		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			$row = PlatformSessionTable::query()
				->registerRuntimeField(new Reference(
					'SAVE', DeliveryTable::class,
					['=this.FINAL_SAVE_DELIVERY_ID' => 'ref.DELIVERY_ID'],
					['join_type' => 'LEFT'],
				))
				->registerRuntimeField(new Reference(
					'RECEIPT', SavedSnapshotTable::class,
					['=this.HOST_DOC_KEY' => 'ref.HOST_DOC_KEY', '=this.FINAL_SAVE_SNAPSHOT_SEQ' => 'ref.SNAPSHOT_SEQ'],
					['join_type' => 'LEFT'],
				))
				->registerRuntimeField(new Reference(
					'VERSION', VersionTable::class,
					['=this.SAVE.RESULT_VERSION_ID' => 'ref.ID', '=this.SAVE.RESULT_OBJECT_ID' => 'ref.OBJECT_ID'],
					['join_type' => 'LEFT'],
				))
				->registerRuntimeField(new Reference(
					'FILE', FileTable::class,
					['=this.SAVE.RESULT_OBJECT_ID' => 'ref.ID'],
					['join_type' => 'LEFT'],
				))
				->setSelect([
					'STATUS', 'FINAL_SAVE_SNAPSHOT_SEQ', 'FINAL_SAVE_EDITOR_KEY', 'SHORT_LINK_ID',
					...array_intersect(['ACCESS_SOURCE_TYPE', 'ACCESS_SOURCE_ID'], SharedEditingSchema::sessionFields()),
					'SAVE_ID' => 'SAVE.ID', 'SAVE_KEY' => 'SAVE.HOST_DOC_KEY', 'SAVE_SEQ' => 'SAVE.SNAPSHOT_SEQ',
					'SAVE_EVENT' => 'SAVE.EVENT', 'SAVE_STATUS' => 'SAVE.STATUS',
					'SAVE_OUTCOME' => 'SAVE.OUTCOME', 'SAVE_REASON' => 'SAVE.REASON',
					'SAVE_OBJECT' => 'SAVE.RESULT_OBJECT_ID', 'SAVE_VERSION' => 'SAVE.RESULT_VERSION_ID',
					'SAVE_CONTENT_VERSION' => 'SAVE.RESULT_CONTENT_VERSION',
					'RECEIPT_OBJECT' => 'RECEIPT.RESULT_OBJECT_ID', 'RECEIPT_VERSION' => 'RECEIPT.RESULT_VERSION_ID',
					'RECEIPT_CONTENT_VERSION' => 'RECEIPT.RESULT_CONTENT_VERSION',
					'VERSION_ID' => 'VERSION.ID', 'CURRENT_CONTENT_VERSION' => 'FILE.GLOBAL_CONTENT_VERSION',
				])
				->where('API_SESSION_ID', $platformSessionId)
				->where('DOCUMENT_SESSION_ID', $session->getId())
				->where('HOST_DOC_KEY', $key)
				->fetch()
			;
			$shortLinkId = $row['SHORT_LINK_ID'] ?? null;
			if (($row['ACCESS_SOURCE_TYPE'] ?? null) === 'unified')
			{
				$shortLinkId ??= $row['ACCESS_SOURCE_ID'] ?? null;
			}
			if (!$row || !$canAccess($shortLinkId === null ? null : (int)$shortLinkId))
			{
				return null;
			}
		}
		finally
		{
			$pool->useMasterOnly(false);
		}

		if ($row['STATUS'] !== PlatformSessionTable::STATUS_TERMINATED || $row['SAVE_ID'] === null)
		{
			return ['state' => 'pending'];
		}
		if (
			$editorKey === null || $editorKey === '' || $row['FINAL_SAVE_EDITOR_KEY'] !== $editorKey
			|| $row['SAVE_KEY'] !== $key
			|| (int)$row['SAVE_SEQ'] !== (int)$row['FINAL_SAVE_SNAPSHOT_SEQ']
			|| $row['SAVE_EVENT'] !== WebhookProcessor::EVENT_SAVED
		)
		{
			return ['state' => 'unknown'];
		}
		if (in_array($row['SAVE_STATUS'], [DeliveryTable::STATUS_PENDING, DeliveryTable::STATUS_STAGED], true))
		{
			return ['state' => 'pending'];
		}
		if ($row['SAVE_STATUS'] === DeliveryTable::STATUS_DONE && $row['SAVE_OUTCOME'] === DeliveryTable::OUTCOME_REFUSED)
		{
			$reason = DeliveryTable::safeRefusalReason($row['SAVE_REASON']);

			return $reason === null ? ['state' => 'refused'] : ['state' => 'refused', 'reason' => $reason];
		}

		return ['state' => $this->isAvailableAppliedVersion($row, $objectId) ? 'applied' : 'unknown'];
	}

	private function isAvailableAppliedVersion(array $row, int $objectId): bool
	{
		if (
			!in_array($row['SAVE_STATUS'], [DeliveryTable::STATUS_APPLIED, DeliveryTable::STATUS_DONE], true)
			|| $row['SAVE_OUTCOME'] !== DeliveryTable::OUTCOME_APPLIED
			|| (int)$row['SAVE_OBJECT'] !== $objectId
			|| (int)$row['RECEIPT_OBJECT'] !== $objectId
			|| ($row['SAVE_VERSION'] === null) !== ($row['RECEIPT_VERSION'] === null)
			|| (int)$row['SAVE_VERSION'] !== (int)$row['RECEIPT_VERSION']
			|| $row['SAVE_CONTENT_VERSION'] === null
			|| $row['RECEIPT_CONTENT_VERSION'] === null
			|| (int)$row['SAVE_CONTENT_VERSION'] !== (int)$row['RECEIPT_CONTENT_VERSION']
		)
		{
			return false;
		}

		return $row['SAVE_VERSION'] !== null
			? $row['VERSION_ID'] !== null
			: $row['CURRENT_CONTENT_VERSION'] !== null
				&& (int)$row['CURRENT_CONTENT_VERSION'] === (int)$row['SAVE_CONTENT_VERSION']
		;
	}
}
