<?php

declare(strict_types=1);

namespace Bitrix\Crm\Integration\UI\RichTextFile\Disk;

use Bitrix\Crm\Service\Container;
use Bitrix\Disk\AttachedObject;
use Bitrix\Main\Application;
use Bitrix\Main\Error;
use Bitrix\Main\Loader;
use Bitrix\Main\Result;
use Throwable;

final class DiskAttachmentCleaner
{
	private static array $normalizationScopes = [];
	private static array $managedDeletions = [];

	public static function withoutFieldCleanup(int $attachedId, callable $delete): mixed
	{
		self::$managedDeletions[$attachedId] = (self::$managedDeletions[$attachedId] ?? 0) + 1;
		try
		{
			return $delete();
		}
		finally
		{
			if (--self::$managedDeletions[$attachedId] === 0)
			{
				unset(self::$managedDeletions[$attachedId]);
			}
		}
	}

	public static function normalizeDuringCleanup(array $userField, mixed $value): ?string
	{
		$scope = end(self::$normalizationScopes);
		if (
			!is_array($scope)
			|| ($userField['ENTITY_ID'] ?? null) !== $scope['entityId']
			|| (int)($userField['ID'] ?? 0) !== $scope['fieldId']
			|| (int)($userField['ENTITY_VALUE_ID'] ?? 0) !== $scope['itemId']
		)
		{
			return null;
		}

		return (new DiskValueFormatter())->normalize((string)$value);
	}

	public static function isVerifiedCleanupUpdate(
		array $data,
		int $entityTypeId,
		?int $itemId,
		string $userFieldEntityId,
	): bool
	{
		$scope = end(self::$normalizationScopes);
		if (
			!is_array($scope)
			|| $itemId !== $scope['itemId']
			|| $entityTypeId !== $scope['entityTypeId']
			|| $userFieldEntityId !== $scope['entityId']
		)
		{
			return false;
		}

		$fields = is_array($data['fields'] ?? null) ? $data['fields'] : $data;
		if ($fields !== [$scope['fieldName'] => $scope['newValue']])
		{
			return false;
		}
		$current = Application::getUserTypeManager()->getUserFields($userFieldEntityId, $itemId);
		if (($current[$scope['fieldName']]['VALUE'] ?? null) !== $scope['oldValue'])
		{
			return false;
		}

		$values = is_array($scope['newValue']) ? $scope['newValue'] : [$scope['newValue']];

		return (new DiskValueSaveAuthorizer())->validatesSavedCleanup(
			$values, $scope['oldValue'], $entityTypeId, $scope['fieldId'], $itemId,
		);
	}

	public function removeDeletedAttachment(array $eventData): bool
	{
		if (
			($eventData['MODULE_ID'] ?? null) !== 'crm'
			|| ($eventData['ENTITY_TYPE'] ?? null) !== Connector::class
			|| !empty($eventData['VERSION_ID'])
		)
		{
			return true;
		}
		$attachedId = (int)($eventData['ID'] ?? 0);
		if (isset(self::$managedDeletions[$attachedId]))
		{
			return true;
		}
		$itemId = (int)($eventData['ENTITY_ID'] ?? 0);
		$context = AttachmentContext::fromOwnerParameters($eventData['OWNER_PARAMETERS'] ?? null);
		if ($attachedId < 1 || $itemId < 1 || $context === null)
		{
			return true;
		}
		if (AttachedObject::loadById($attachedId) instanceof AttachedObject)
		{
			return true;
		}

		$factory = Container::getInstance()->getFactory($context->entityTypeId);
		$ufEntityId = $factory?->getUserFieldEntityId();
		if (!is_string($ufEntityId) || !$this->isSupportedField($context->entityTypeId, $ufEntityId))
		{
			return true;
		}
		$definition = \CUserTypeEntity::GetByID($context->ufId);
		if (
			!is_array($definition)
			|| ($definition['ENTITY_ID'] ?? null) !== $ufEntityId
			|| ($definition['USER_TYPE_ID'] ?? null) !== 'rich_text'
		)
		{
			return true;
		}

		try
		{
			$fieldName = $definition['FIELD_NAME'];
			$field = Application::getUserTypeManager()->getUserFields($ufEntityId, $itemId)[$fieldName] ?? null;
			if (!is_array($field))
			{
				return true;
			}
			$oldValue = $field['VALUE'] ?? null;
			$values = is_array($oldValue) ? $oldValue : [$oldValue];
			$changed = false;
			foreach ($values as &$value)
			{
				if (!is_string($value))
				{
					continue;
				}
				$newValue = $this->stripAttachment($value, (string)$attachedId);
				$changed = $changed || $newValue !== $value;
				$value = $newValue;
			}
			unset($value);
			if ($changed)
			{
				$newValue = is_array($oldValue) ? $values : $values[0];
				self::$normalizationScopes[] = [
					'entityId' => $ufEntityId,
					'entityTypeId' => $context->entityTypeId,
					'fieldId' => $context->ufId,
					'fieldName' => $fieldName,
					'itemId' => $itemId,
					'oldValue' => $oldValue,
					'newValue' => $newValue,
				];
				try
				{
					if (!Application::getUserTypeManager()->Update(
						$ufEntityId, $itemId, [$fieldName => $newValue], 0,
					))
					{
						throw new \RuntimeException('Could not remove a deleted Disk link from CRM rich text.');
					}
				}
				finally
				{
					array_pop(self::$normalizationScopes);
				}
			}
			return true;
		}
		catch (Throwable)
		{
			return false;
		}
	}

	public static function scheduleDeletedAttachmentRetry(array $eventData): void
	{
		$attachedId = (int)($eventData['ID'] ?? 0);
		if (isset(self::$managedDeletions[$attachedId]))
		{
			return;
		}
		$itemId = (int)($eventData['ENTITY_ID'] ?? 0);
		$context = AttachmentContext::fromOwnerParameters($eventData['OWNER_PARAMETERS'] ?? null);
		if ($attachedId < 1 || $itemId < 1 || $context === null)
		{
			return;
		}
		\CAgent::AddAgent(
			self::retryCall($attachedId, $itemId, $context->entityTypeId, $context->ufId),
			'crm', 'N', 300,
		);
	}

	public static function retryDeletedAttachment(int $attachedId, int $itemId, int $entityTypeId, int $ufId): string
	{
		$context = AttachmentContext::forField($entityTypeId, $ufId);
		if ($context === null)
		{
			return '';
		}
		$success = (new self())->removeDeletedAttachment([
			'MODULE_ID' => 'crm',
			'ENTITY_TYPE' => Connector::class,
			'ENTITY_ID' => (string)$itemId,
			'ID' => (string)$attachedId,
			'VERSION_ID' => null,
			'OWNER_PARAMETERS' => $context->toOwnerParameters(),
		]);

		return $success ? '' : self::retryCall($attachedId, $itemId, $entityTypeId, $ufId);
	}

	private static function retryCall(int $attachedId, int $itemId, int $entityTypeId, int $ufId): string
	{
		return '\\' . self::class . '::retryDeletedAttachment('
			. $attachedId . ', ' . $itemId . ', ' . $entityTypeId . ', ' . $ufId . ');';
	}

	private function stripAttachment(string $value, string $attachedId): string
	{
		$parsed = DiskValueParser::parseCached($value);
		$output = '';
		$offset = 0;
		foreach ($parsed->nodes as $node)
		{
			if ($node->fileId !== $attachedId)
			{
				continue;
			}
			$output .= substr($value, $offset, $node->offset - $offset);
			$last = $output !== '' ? substr($output, -1) : '';
			$next = $value[$node->offset + $node->length] ?? '';
			if (
				$last !== ''
				&& $next !== ''
				&& preg_match('/^[\x09-\x0D\x20]$/D', $last) !== 1
				&& preg_match('/^[\x09-\x0D\x20]$/D', $next) !== 1
			)
			{
				$output .= ' ';
			}
			$offset = $node->offset + $node->length;
		}

		return $offset === 0 ? $value : $output . substr($value, $offset);
	}

	public function deleteFieldValues(array $field, iterable $savedValues): Result
	{
		$result = new Result();
		$ufId = (int)($field['ID'] ?? 0);
		$ufEntityId = $field['ENTITY_ID'] ?? null;
		if ($ufId < 1 || !is_string($ufEntityId) || $ufEntityId === '')
		{
			return $result;
		}

		$entityTypeId = (int)\CCrmOwnerType::ResolveIDByUFEntityID($ufEntityId);
		if (!$this->isSupportedField($entityTypeId, $ufEntityId) || !Loader::includeModule('disk'))
		{
			return $result;
		}

		$connection = Application::getConnection();
		$transactionStarted = false;
		try
		{
			$connection->startTransaction();
			$transactionStarted = true;
			$attachedIds = [];
			foreach ($savedValues as $value)
			{
				if (!is_string($value))
				{
					continue;
				}
				foreach (DiskValueParser::parseCached($value)->uniqueFileIds as $id)
				{
					if (preg_match('/^[1-9][0-9]*$/D', $id) === 1)
					{
						$attachedIds[(int)$id] = true;
						if (count($attachedIds) >= 100)
						{
							$this->detachFieldIds(array_keys($attachedIds), $field, $entityTypeId, $ufId, $result);
							if (!$result->isSuccess())
							{
								break 2;
							}
							$attachedIds = [];
						}
					}
				}
			}
			if ($result->isSuccess())
			{
				$this->detachFieldIds(array_keys($attachedIds), $field, $entityTypeId, $ufId, $result);
			}
			if ($result->isSuccess())
			{
				$connection->commitTransaction();
				$transactionStarted = false;
			}
		}
		catch (Throwable)
		{
			$result->addError(new Error('Could not remove CRM rich text file bindings.', 'CRM_RTF_DETACH_FAILED'));
		}
		finally
		{
			if ($transactionStarted)
			{
				try
				{
					$connection->rollbackTransaction();
				}
				catch (\Bitrix\Main\DB\TransactionException $exception)
				{
					if ($exception->getMessage() !== 'Nested rollbacks are unsupported.')
					{
						throw $exception;
					}
				}
			}
		}

		return $result;
	}

	private function detachFieldIds(array $attachedIds, array $field, int $entityTypeId, int $ufId, Result $result): void
	{
		foreach ($attachedIds as $id)
		{
			try
			{
				$attached = AttachedObject::loadById($id);
				if (
					!$attached instanceof AttachedObject
					|| $attached->getModuleId() !== 'crm'
					|| $attached->getEntityType() !== Connector::class
					|| $attached->getVersionId()
					|| !AttachmentContext::fromOwnerParameters($attached->getOwnerParameters())?->matches(
						$entityTypeId, $ufId,
					)
					|| ($field['ENTITY_VALUE_ID'] ?? null) !== null
						&& (string)$attached->getEntityId() !== (string)$field['ENTITY_VALUE_ID']
				)
				{
					continue;
				}
				if (!self::withoutFieldCleanup(
					$id,
					static fn(): bool => (new DiskAttachmentDetacher())->detach($attached),
				))
				{
					$result->addError(new Error('Could not remove a CRM rich text file binding.', 'CRM_RTF_DETACH_FAILED'));
					return;
				}
			}
			catch (Throwable)
			{
				$result->addError(new Error('Could not remove a CRM rich text file binding.', 'CRM_RTF_DETACH_FAILED'));
				return;
			}
		}
	}

	private function isSupportedField(int $entityTypeId, string $ufEntityId): bool
	{
		if (!in_array($entityTypeId, [
			\CCrmOwnerType::Lead,
			\CCrmOwnerType::Deal,
			\CCrmOwnerType::Contact,
			\CCrmOwnerType::Company,
			\CCrmOwnerType::Quote,
		], true) && !\CCrmOwnerType::isPossibleDynamicTypeId($entityTypeId))
		{
			return false;
		}

		return Container::getInstance()->getFactory($entityTypeId)?->getUserFieldEntityId() === $ufEntityId;
	}
}
