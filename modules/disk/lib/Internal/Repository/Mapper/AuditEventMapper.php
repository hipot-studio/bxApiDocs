<?php

declare(strict_types=1);

namespace Bitrix\Disk\Internal\Repository\Mapper;

use Bitrix\Disk\Internal\Entity\Audit\AuditChannel;
use Bitrix\Disk\Internal\Entity\Audit\AuditInitiator;
use Bitrix\Disk\Internal\Entity\Audit\AuditMessage;
use Bitrix\Disk\Internal\Entity\Audit\AuditTarget;
use Bitrix\Disk\Internal\Enum\Audit\AuditEventCode;
use Bitrix\Disk\Internal\Service\Audit\AuditSettingsEventFactory;
use Bitrix\Disk\Internal\Service\Audit\AuditStoredDetails;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\Web\Json;
use InvalidArgumentException;

final class AuditEventMapper
{
	private const CODES = [
		'EVENT_CODE' => [
			AuditEventCode::ObjectCreated->value => 1,
			AuditEventCode::ObjectContentChanged->value => 2,
			AuditEventCode::ObjectCopied->value => 3,
			AuditEventCode::ObjectRenamed->value => 4,
			AuditEventCode::ObjectMoved->value => 5,
			AuditEventCode::ObjectMarkedDeleted->value => 6,
			AuditEventCode::ObjectRestored->value => 7,
			AuditEventCode::ObjectPermanentlyDeleted->value => 8,
			AuditEventCode::TrashcanEmptied->value => 9,
			AuditEventCode::RightsSubjectAdded->value => 10,
			AuditEventCode::RightsSubjectChanged->value => 11,
			AuditEventCode::RightsSubjectRemoved->value => 12,
			AuditEventCode::RightsInheritanceEnabled->value => 13,
			AuditEventCode::RightsInheritanceDisabled->value => 14,
			AuditEventCode::RightsCascadeChanged->value => 15,
			AuditEventCode::PublicLinkCreated->value => 16,
			AuditEventCode::PublicLinkTtlChanged->value => 17,
			AuditEventCode::PublicLinkPasswordEnabled->value => 18,
			AuditEventCode::PublicLinkPasswordDisabled->value => 19,
			AuditEventCode::PublicLinkAccessChanged->value => 20,
			AuditEventCode::PublicLinkDisabled->value => 21,
			AuditEventCode::UnifiedLinkAccessChanged->value => 22,
			AuditEventCode::AuditLogOpened->value => 23,
			AuditSettingsEventFactory::EVENT_ENABLED => 24,
			AuditSettingsEventFactory::EVENT_DISABLED => 25,
			AuditSettingsEventFactory::EVENT_RETENTION_CHANGED => 26,
			AuditEventCode::GroupCopyStarted->value => 27,
			AuditEventCode::BulkMoved->value => 28,
			AuditEventCode::BulkMarkedDeleted->value => 29,
			AuditEventCode::BulkRestored->value => 30,
			AuditEventCode::BulkPermanentlyDeleted->value => 31,
			AuditEventCode::BulkCopied->value => 32,
			AuditEventCode::UploadQueued->value => 33,
			AuditEventCode::UploadFinished->value => 34,
		],
		'CHANNEL' => [
			AuditChannel::WEB => 1,
			AuditChannel::MOBILE => 2,
			AuditChannel::DESKTOP => 3,
			AuditChannel::API => 4,
			AuditChannel::SYSTEM => 5,
			AuditChannel::BIZPROC => 6,
		],
		'TARGET_TYPE' => [
			AuditTarget::TYPE_FILE => 1,
			AuditTarget::TYPE_FOLDER => 2,
			AuditTarget::TYPE_RIGHTS => 3,
			AuditTarget::TYPE_PUBLIC_LINK => 4,
			AuditTarget::TYPE_UNIFIED_LINK => 5,
			AuditTarget::TYPE_TRASHCAN => 6,
			AuditTarget::TYPE_AUDIT_SETTINGS => 7,
			AuditTarget::TYPE_AUDIT_LOG => 8,
			AuditTarget::TYPE_BULK_OPERATION => 9,
			AuditTarget::TYPE_UPLOAD_QUEUE => 10,
		],
	];

	public static function encodeCode(string $field, string $code): int
	{
		return self::CODES[$field][$code] ?? throw new InvalidArgumentException('Unknown disk audit code.');
	}

	public static function decodeRow(array $row): array
	{
		foreach (self::CODES as $field => $codes)
		{
			$code = array_search((int)$row[$field], $codes, true);
			if ($code === false)
			{
				throw new InvalidArgumentException('Unknown stored disk audit code.');
			}

			$row[$field] = $code;
		}

		return $row;
	}

	public function convertToFields(AuditMessage $message): array
	{
		$isPerson = in_array(
			$message->initiator->type,
			[AuditInitiator::TYPE_EMPLOYEE, AuditInitiator::TYPE_EXTERNAL_USER],
			true,
		);

		return [
			'IDEMPOTENCY_KEY' => hex2bin($message->idempotencyKey),
			'EVENT_CODE' => self::encodeCode('EVENT_CODE', $message->eventCode),
			'RESULT' => $message->result,
			'OCCURRED_AT' => clone $message->occurredAt,
			'CREATED_AT' => new DateTime(),
			'STORAGE_ID' => $message->storageId,
			'STORAGE_NAME' => $message->storageName,
			'INITIATOR_TYPE' => $message->initiator->type,
			'INITIATOR_ID' => $message->initiator->id,
			'INITIATOR_NAME' => $isPerson ? null : $message->initiator->name,
			'IP' => $message->initiator->ip,
			'CHANNEL' => self::encodeCode('CHANNEL', $message->channel),
			'CONTEXT' => $message->context->type,
			'CONTEXT_ENTITY_TYPE' => $message->context->entityType,
			'CONTEXT_ENTITY_ID' => $message->context->entityId,
			'CONTEXT_ENTITY_NAME' => $message->context->entityName,
			'TARGET_TYPE' => self::encodeCode('TARGET_TYPE', $message->target->type),
			'TARGET_ID' => $message->target->id,
			'TARGET_NAME' => $message->target->name,
			'TARGET_NAME_SEARCH' => $message->target->nameSearch,
			'TARGET_PATH' => $this->getParentPath($message->target),
			'TARGET_PARENT_ID' => $message->target->parentId,
			'SUBJECT_TYPE' => $message->subject->type,
			'SUBJECT_ID' => $message->subject->id,
			'DETAILS' => $this->encodeDetails($message),
		];
	}

	private function getParentPath(AuditTarget $target): ?string
	{
		$suffix = '/' . $target->name;
		if ($target->path === null || !str_ends_with($target->path, $suffix))
		{
			return null;
		}

		$parent = substr($target->path, 0, -strlen($suffix));

		return $parent === '' ? '/' : $parent;
	}

	private function encodeDetails(AuditMessage $message): ?string
	{
		$defaults = AuditStoredDetails::defaults(
			$message->eventCode,
			$message->result,
			$message->target->type,
			$message->subject->id,
		);
		$details = array_diff_key($message->details, $defaults);

		return $details === [] ? null : Json::encode($details);
	}
}
