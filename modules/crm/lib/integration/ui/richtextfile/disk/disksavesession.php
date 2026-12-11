<?php

declare(strict_types=1);

namespace Bitrix\Crm\Integration\UI\RichTextFile\Disk;

use Bitrix\Crm\Service\Container;
use Bitrix\Disk\AttachedObject;
use Bitrix\Main\Application;
use Bitrix\Main\UserField\Internal\UserFieldHelper;
use InvalidArgumentException;
use RuntimeException;

/** Coordinates a CRM item write with the final Disk binding after the item receives its ID. */
final class DiskSaveSession
{
	public const ITEM_CONTEXT_KEY = 'crm.rich_text_disk.save_session';
	private array $written = [];
	private array $persisted = [];

	private function __construct(
		private readonly int $entityTypeId,
		private readonly int $userId,
		private readonly array $fields,
		private readonly string $userFieldEntityId,
	)
	{
	}

	public static function prepare(
		array $data,
		int $entityTypeId,
		?int $itemId,
		array $type,
		string $userFieldEntityId,
		bool $isDynamic,
		int $userId,
	): ?self
	{
		if (
			$isDynamic
			&& DiskAttachmentCleaner::isVerifiedCleanupUpdate(
				$data, $entityTypeId, $itemId, $userFieldEntityId,
			)
		)
		{
			return null;
		}

		$rawData = is_array($data['fields'] ?? null) ? $data['fields'] : $data;
		if (
			!self::containsDiskMarkup(array_values($rawData))
			&& ($itemId === null || !self::hasUserFieldInput($rawData))
		)
		{
			return null;
		}
		$factory = Container::getInstance()->getFactory($entityTypeId);
		if ($factory === null)
		{
			return null;
		}

		$definitions = [];
		foreach ($factory->getUserFields() as $definition)
		{
			if (($definition['USER_TYPE_ID'] ?? null) === 'rich_text')
			{
				$definitions[$definition['FIELD_NAME']] = $definition;
			}
		}
		if ($definitions === [])
		{
			return null;
		}

		$fields = [];
		$oldFields = $itemId === null ? [] : Application::getUserTypeManager()->getUserFields(
			$userFieldEntityId, $itemId,
		);
		$post = Application::getInstance()->getContext()->getRequest()->getPostList()->toArray();
		$now = time();
		foreach ($definitions as $fieldName => $definition)
		{
			if (!array_key_exists($fieldName, $rawData))
			{
				continue;
			}
			$raw = $rawData[$fieldName];
			$values = array_map(
				static fn(mixed $value): mixed => $value === null || $value === false ? '' : $value,
				is_array($raw) ? array_values($raw) : [$raw],
			);
			$oldValue = $oldFields[$fieldName]['VALUE'] ?? null;
			$oldValues = is_array($oldValue) ? $oldValue : [$oldValue];
			if (!self::containsDiskMarkup($values) && !self::containsDiskNodes($oldValues))
			{
				continue;
			}
			if ((int)$definition['ID'] < 1)
			{
				throw new InvalidArgumentException('A CRM file save requires an identified field.');
			}

			$trustedCopyIds = DiskCopyIntent::trustedObjectIds(
				$entityTypeId, (int)$definition['ID'], $itemId, $userId, $values,
			);
			$validated = DiskCopyIntent::authorize(
				$entityTypeId, (int)$definition['ID'], $itemId, $userId, $values,
			);
			$trustedCopy = $trustedCopyIds !== null;
			if ($validated === null)
			{
				if ($userId < 1)
				{
					throw new InvalidArgumentException('A CRM file save requires an identified user.');
				}
				$request = SaveProofRequest::fromPost($post, (int)$definition['ID']);
				if ($request === null && !self::containsDiskNodes($oldValues) && !self::containsDiskNodes($values))
				{
					continue;
				}
				$requiresProof = false;
				foreach ($values as $value)
				{
					if (!is_string($value))
					{
						continue;
					}
					foreach (DiskValueParser::parseCached($value)->uniqueFileIds as $id)
					{
						$requiresProof = $requiresProof || str_starts_with($id, 'n');
					}
				}
				$scope = ($requiresProof ? $request?->signedScope : null) ?? (new UploadScope())->sign(
					$userId, $entityTypeId, (int)$definition['ID'], $itemId, bin2hex(random_bytes(16)), $now + 60,
				);
				$claims = (new UploadScope())->resolveForUser($scope, $userId, $now);
				if (
					$claims === null
					|| $claims['entityTypeId'] !== $entityTypeId
					|| $claims['ufId'] !== (int)$definition['ID']
					|| $claims['itemId'] !== $itemId
				)
				{
					throw new InvalidArgumentException('The Disk save scope does not match this CRM field.');
				}
				$validated = (new DiskValueSaveAuthorizer())->validate(
					$values, $scope, $request?->proofs ?? [], $userId, $now, $trustedCopyIds ?? [],
				);
			}
			if (!$validated->isValid)
			{
				throw new InvalidArgumentException('CRM rich text contains an unauthorized Disk file.');
			}
			if ($definition['MULTIPLE'] === 'Y')
			{
				self::ensureMultipleTableExists($type, $definition, $userFieldEntityId, $isDynamic);
			}
			$fields[$fieldName] = [
				'definition' => $definition,
				'validation' => $validated,
				'trustedCopy' => $trustedCopy,
			];
		}

		return $fields === [] ? null : new self(
			$entityTypeId, $userId, $fields, $userFieldEntityId,
		);
	}

	public function matchesField(array $userField, int $itemId): bool
	{
		$fieldName = $userField['FIELD_NAME'] ?? null;
		$definition = is_string($fieldName) ? ($this->fields[$fieldName] ?? null) : null;
		$fieldValueId = (int)($userField['VALUE_ID'] ?? $userField['ENTITY_VALUE_ID'] ?? 0);

		return $definition !== null
			&& ($userField['ENTITY_ID'] ?? null) === $this->userFieldEntityId
			&& (int)($userField['ID'] ?? 0) === (int)$definition['definition']['ID']
			&& $itemId > 0
			&& $fieldValueId === $itemId;
	}

	public static function normalizeSavedFieldValue(array $userField, string $value): ?string
	{
		$entityTypeId = match ($userField['ENTITY_ID'] ?? null)
		{
			'CRM_LEAD' => \CCrmOwnerType::Lead,
			'CRM_DEAL' => \CCrmOwnerType::Deal,
			'CRM_CONTACT' => \CCrmOwnerType::Contact,
			'CRM_COMPANY' => \CCrmOwnerType::Company,
			'CRM_QUOTE' => \CCrmOwnerType::Quote,
			default => null,
		};
		$ufId = (int)($userField['ID'] ?? 0);
		$itemId = (int)($userField['VALUE_ID'] ?? 0);
		if (
			$entityTypeId === null
			|| $ufId < 1
			|| $itemId < 1
			|| stripos($value, '[disk') === false
			|| !(new DiskValueSaveAuthorizer())->validatesSavedCleanup(
				[$value], $userField['VALUE'] ?? null, $entityTypeId, $ufId, $itemId,
			)
		)
		{
			return null;
		}

		return (new DiskValueFormatter())->normalize($value);
	}

	public function finalizeField(string $fieldName, int $itemId): mixed
	{
		$field = $this->fields[$fieldName]
			?? throw new InvalidArgumentException('The field is not part of the CRM Disk save.');
		if ($itemId < 1)
		{
			throw new RuntimeException('The CRM item has no ID for Disk binding.');
		}
		if (array_key_exists($fieldName, $this->written))
		{
			return $this->written[$fieldName];
		}

		$definition = $field['definition'];
		$committed = (new DiskValueCommitter())->bind(
			$field['validation'], $this->entityTypeId, (int)$definition['ID'], $itemId, $this->userId,
			$field['trustedCopy'],
		);
		$formatter = new DiskValueFormatter();
		$values = array_map($formatter->normalize(...), $committed->values);
		if ($definition['MULTIPLE'] === 'Y')
		{
			$values = array_values(array_filter($values, static fn(string $value): bool => $value !== ''));
		}
		$final = $definition['MULTIPLE'] === 'Y' ? $values : ($values[0] ?? '');
		$this->written[$fieldName] = $final;
		return $final;
	}

	public function afterFieldPersisted(string $fieldName, int $itemId): void
	{
		$field = $this->fields[$fieldName] ?? null;
		if (
			$field === null
			|| !array_key_exists($fieldName, $this->written)
			|| isset($this->persisted[$fieldName])
		)
		{
			return;
		}

		$final = $this->written[$fieldName];
		$values = is_array($final) ? $final : [$final];
		$this->detachRemoved($itemId, (int)$field['definition']['ID'], $values);
		$this->persisted[$fieldName] = true;
	}

	private static function containsDiskMarkup(array $values): bool
	{
		foreach ($values as $value)
		{
			if (is_array($value) && self::containsDiskMarkup($value))
			{
				return true;
			}
			if (is_string($value) && stripos($value, '[disk') !== false)
			{
				return true;
			}
		}

		return false;
	}

	private static function containsDiskNodes(array $values): bool
	{
		foreach ($values as $value)
		{
			if (is_string($value) && DiskValueParser::parseCached($value)->nodes !== [])
			{
				return true;
			}
		}

		return false;
	}

	private static function hasUserFieldInput(array $data): bool
	{
		foreach (array_keys($data) as $fieldName)
		{
			if (is_string($fieldName) && str_starts_with($fieldName, 'UF_'))
			{
				return true;
			}
		}

		return false;
	}

	private function detachRemoved(int $itemId, int $ufId, array $values): void
	{
		$active = [];
		foreach ($values as $value)
		{
			foreach (DiskValueParser::parseCached($value)->uniqueFileIds as $id)
			{
				$active[$id] = true;
			}
		}
		foreach (AttachedObject::getModelList(['filter' => [
			'=MODULE_ID' => 'crm',
			'=ENTITY_TYPE' => Connector::class,
			'=ENTITY_ID' => (string)$itemId,
		]]) as $attached)
		{
			if (
				$attached instanceof AttachedObject
				&& AttachmentContext::fromOwnerParameters($attached->getOwnerParameters())?->matches(
					$this->entityTypeId, $ufId,
				)
				&& !isset($active[(string)$attached->getId()])
				&& !DiskAttachmentCleaner::withoutFieldCleanup(
					(int)$attached->getId(),
					static fn(): bool => (new DiskAttachmentDetacher())->detach($attached),
				)
			)
			{
				throw new RuntimeException('Could not remove an obsolete CRM file binding.');
			}
		}
	}

	private static function ensureMultipleTableExists(
		array $type, array $definition, string $entityId, bool $isDynamic,
	): void
	{
		if ($isDynamic)
		{
			[$factory] = UserFieldHelper::getInstance()->parseUserFieldEntityId($entityId);
			$typeDataClass = $factory->getTypeDataClass();
			$table = $typeDataClass::getMultipleValueTableName($type, $definition);
		}
		else
		{
			$table = 'b_utm_' . strtolower($entityId);
		}
		if (!Application::getConnection()->isTableExists($table))
		{
			throw new RuntimeException('The CRM multiple user field storage is not ready.');
		}
	}

}
