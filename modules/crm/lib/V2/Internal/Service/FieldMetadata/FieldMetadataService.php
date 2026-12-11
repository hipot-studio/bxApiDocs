<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\FieldMetadata;

use Bitrix\Crm\V2\Internal\Entity\FieldMetadata\FieldMetadata;
use Bitrix\Crm\V2\Internal\Entity\SystemField\EffectiveDescription;
use Bitrix\Crm\V2\Internal\Entity\SystemField\NameDictionary;
use Bitrix\Crm\V2\Internal\Repository\FieldMetadata\FieldMetadataSourceInterface;
use Bitrix\Crm\V2\Internal\Service\Item\CustomFieldRegistry;
use Bitrix\Crm\V2\Internal\Service\SystemField\FieldDescriptionResolver;
use Bitrix\Crm\V2\Internal\Service\SystemField\FieldNameMap;
use Bitrix\Crm\V2\Internal\Service\SystemField\Multifield\MultifieldAvailability;
use Bitrix\Crm\V2\Internal\Service\SystemField\SurfaceAvailability;
use Bitrix\Crm\V2\Public\EntityType;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Localization\LocalizableMessage;

/**
 * @internal
 */
final class FieldMetadataService
{
	public function __construct(
		private readonly FieldMetadataSourceInterface $source,
		private readonly CustomFieldRegistry $customFieldRegistry,
		?SurfaceAvailability $systemFieldAvailability = null,
		?FieldDescriptionResolver $systemFieldDescriptions = null,
		?FieldNameMap $fieldNameMap = null,
		?MultifieldAvailability $multifieldAvailability = null,
	)
	{
		$serviceLocator = ServiceLocator::getInstance();

		$this->systemFieldAvailability = $systemFieldAvailability
			?? $serviceLocator->get(SurfaceAvailability::class)
		;
		$this->multifieldAvailability = $multifieldAvailability
			?? $serviceLocator->get(MultifieldAvailability::class)
		;
		$this->systemFieldDescriptions = $systemFieldDescriptions
			?? $serviceLocator->get(FieldDescriptionResolver::class)
		;
		$this->fieldNameMap = $fieldNameMap ?? $serviceLocator->get(FieldNameMap::class);
	}

	private readonly SurfaceAvailability $systemFieldAvailability;
	private readonly MultifieldAvailability $multifieldAvailability;
	private readonly FieldDescriptionResolver $systemFieldDescriptions;
	private readonly FieldNameMap $fieldNameMap;

	/**
	 * @return FieldMetadata[]
	 */
	public function getAll(EntityType $entityType, int $userId, string $languageId): array
	{
		$fullFields = $this->source->getAll($entityType);
		[$userDefinitions, $visibleUserNames] = $this->getUserFieldContext($entityType, $userId, $languageId);
		$unavailableSystemNames = $this->getUnavailableSystemFieldNames($entityType, $userId);
		$systemFieldDescriptions = $this->getSystemFieldDescriptions($entityType, $languageId);
		$projectedFields = [];

		foreach ($fullFields as $field)
		{
			if (!$this->isFieldVisible($field, $visibleUserNames, $unavailableSystemNames))
			{
				continue;
			}

			$projectedFields[] = $this->projectField(
				$field,
				$userDefinitions,
				$entityType,
				$languageId,
				$systemFieldDescriptions,
			);
		}

		return $projectedFields;
	}

	public function getByName(
		EntityType $entityType,
		string $name,
		int $userId,
		string $languageId,
	): ?FieldMetadata
	{
		$field = $this->source->getByName($entityType, $name);
		if ($field === null)
		{
			return null;
		}

		// The early exit for a field that is not a field of the user stands AFTER the availability of
		// the field is asked about: a system field closed to the reader is answered the way an unknown
		// name is, so the two are indistinguishable from the outside.
		if ($this->isSystemField($field))
		{
			$unavailableSystemNames = $this->getUnavailableSystemFieldNames($entityType, $userId);
			if (!$this->isFieldVisible($field, [], $unavailableSystemNames))
			{
				return null;
			}

			return $this->projectField(
				$field,
				[],
				$entityType,
				$languageId,
				$this->getSystemFieldDescriptions($entityType, $languageId),
			);
		}

		[$userDefinitions, $visibleUserNames] = $this->getUserFieldContext($entityType, $userId, $languageId);
		if (!$this->isFieldVisible($field, $visibleUserNames, []))
		{
			return null;
		}

		// No descriptions of system fields are asked for here: a field of the user and the companion of
		// one carry their own, out of HELP_MESSAGE.
		return $this->projectField($field, $userDefinitions, $entityType, $languageId, []);
	}

	/**
	 * The descriptions an administrator wrote for the system fields of the entity type, in the language
	 * of the answer: canonical name => the text that won the priority. Asked once per answer of the
	 * service and never per field (rule 6 of the decision).
	 *
	 * The level is always "all pipelines": the service has no pipeline in its signature, and the first
	 * iteration of the setting describes a field for every pipeline at once.
	 *
	 * @return array<string, EffectiveDescription>
	 */
	private function getSystemFieldDescriptions(EntityType $entityType, string $languageId): array
	{
		return $this->systemFieldDescriptions->getDescriptions($entityType, null, $languageId);
	}

	/**
	 * The system fields closed to this reader, spelled in the dictionary of REST v3 - the one the
	 * names of the metadata themselves are spelled in (API-08).
	 *
	 * The pipeline is not part of the context here: the service has none in its signature, so the
	 * union of the restrictions of every pipeline of the entity type is applied. Asked once per
	 * answer of the service and never per field (rule 6 of the decision).
	 *
	 * A hidden type of a multifield takes all of its keys out, the flag of presence among them (API-30).
	 *
	 * @return array<string, true>
	 */
	private function getUnavailableSystemFieldNames(EntityType $entityType, int $userId): array
	{
		$names = [
			...$this->systemFieldAvailability->unavailableNames($entityType, null, $userId, NameDictionary::RestV3),
			...$this->multifieldAvailability->unavailableNames($entityType, null, $userId, NameDictionary::RestV3),
		];

		return array_fill_keys($names, true);
	}

	private function isSystemField(FieldMetadata $field): bool
	{
		return !$field->isUserField && $field->sourceUserFieldName === null;
	}

	/**
	 * @return array{0: array<string, array<string, mixed>>, 1: array<string, array<string, mixed>>}
	 */
	private function getUserFieldContext(EntityType $entityType, int $userId, string $languageId): array
	{
		$userDefinitions = $this->customFieldRegistry->getUserFields($entityType, $languageId, $userId);
		$forbiddenNames = array_fill_keys(
			$this->customFieldRegistry->getHiddenFieldNames($entityType, $userId),
			true,
		);

		return [$userDefinitions, array_diff_key($userDefinitions, $forbiddenNames)];
	}

	/**
	 * Is the field there for this reader: a system field follows the setting of its availability, a
	 * field of the user and the companion of one follow the visibility of user fields.
	 *
	 * @param array<string, array<string, mixed>> $visibleUserNames
	 * @param array<string, true> $unavailableSystemNames names of REST v3 closed to the reader
	 */
	private function isFieldVisible(
		FieldMetadata $field,
		array $visibleUserNames,
		array $unavailableSystemNames,
	): bool
	{
		if ($this->isSystemField($field))
		{
			return !isset($unavailableSystemNames[$field->name]);
		}

		if ($field->isUserField && !array_key_exists($field->name, $visibleUserNames))
		{
			return false;
		}

		return $field->sourceUserFieldName === null
			|| array_key_exists($field->sourceUserFieldName, $visibleUserNames);
	}

	/**
	 * @param array<string, array<string, mixed>> $userDefinitions
	 * @param array<string, EffectiveDescription> $systemFieldDescriptions canonicalName => description
	 */
	private function projectField(
		FieldMetadata $field,
		array $userDefinitions,
		EntityType $entityType,
		string $languageId,
		array $systemFieldDescriptions,
	): FieldMetadata
	{
		$projectedField = $this->localizeSystemField($field, $languageId);
		$projectedField = $this->describeSystemField($projectedField, $entityType, $systemFieldDescriptions);

		if ($field->isUserField)
		{
			$definition = $userDefinitions[$field->name];
			$projectedField = $field->withTitleAndDescription(
				$this->getUserFieldTitle($definition, $field->name),
				$this->emptyToNull($definition['HELP_MESSAGE'] ?? null),
			);
		}

		if ($field->sourceUserFieldName !== null)
		{
			if (str_ends_with($field->name, '_data'))
			{
				$definition = $userDefinitions[$field->sourceUserFieldName] ?? null;
				if (is_array($definition))
				{
					$projectedField = $projectedField->withTitleAndDescription(
						$this->getUserFieldTitle($definition, $field->sourceUserFieldName),
						$this->emptyToNull($definition['HELP_MESSAGE'] ?? null),
					);
				}
			}
			else
			{
				$projectedField = $projectedField->withTitleAndDescription(null, null);
			}
		}

		return $projectedField;
	}

	/**
	 * Puts the description an administrator wrote over the one the attribute of the DTO declares. The
	 * title the field arrived with is kept: the wording of a name and the wording of a hint are two
	 * settings, and only one of them is being replaced here.
	 *
	 * The guard of {@see self::localizeSystemField()} is deliberately not repeated: it looks at the title
	 * alone, which says nothing about the description - copied here, it would silently switch the
	 * substitution off for every field whose name is not a phrase of the product.
	 *
	 * The text travels raw, the way the contract of a public API wants it, and the consumer of the
	 * metadata encodes it (ALG-20). A description does not turn a system field into a field of the user:
	 * nothing but the description of the field changes here.
	 *
	 * @param array<string, EffectiveDescription> $descriptions canonicalName => description
	 */
	private function describeSystemField(
		FieldMetadata $field,
		EntityType $entityType,
		array $descriptions,
	): FieldMetadata
	{
		if ($descriptions === [] || !$this->isSystemField($field))
		{
			return $field;
		}

		$canonicalName = $this->fieldNameMap->toCanonical($entityType, $field->name);
		$description = $canonicalName === null ? null : ($descriptions[$canonicalName] ?? null);
		$text = $this->emptyToNull($description?->text);
		if ($text === null)
		{
			return $field;
		}

		return $field->withTitleAndDescription($field->title, $text);
	}

	private function localizeSystemField(
		FieldMetadata $field,
		string $languageId,
	): FieldMetadata
	{
		if ($field->isUserField || $field->sourceUserFieldName !== null || !$field->title instanceof LocalizableMessage)
		{
			return $field;
		}

		$title = $field->title->localize($languageId) ?? $field->name;

		return $field->withTitleAndDescription($title, $field->description);
	}

	/**
	 * @param array<string, mixed> $definition
	 */
	private function getUserFieldTitle(array $definition, string $fieldName): string
	{
		foreach (
			[
				$definition['EDIT_FORM_LABEL'] ?? null,
				$definition['LIST_COLUMN_LABEL'] ?? null,
				$definition['LIST_FILTER_LABEL'] ?? null,
				$fieldName,
			] as $value
		)
		{
			if ($value !== null && $value !== '')
			{
				return (string)$value;
			}
		}

		return $fieldName;
	}

	private function emptyToNull(mixed $value): ?string
	{
		return $value === null || $value === '' ? null : (string)$value;
	}
}
