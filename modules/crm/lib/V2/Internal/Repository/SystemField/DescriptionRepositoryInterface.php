<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Repository\SystemField;

use Bitrix\Crm\V2\Internal\Entity\SystemField\FieldDescription;
use Bitrix\Crm\V2\Internal\Entity\SystemField\SystemFieldKey;
use Bitrix\Crm\V2\Public\EntityType;
use Bitrix\Main\Result;

/**
 * Access to the stored descriptions of system fields. An implementation hides the ORM model
 * ({@see \Bitrix\Crm\V2\Internal\Model\SystemField\FieldDescriptionTable}) and speaks
 * {@see FieldDescription} only - the table has no second reader, so a text reaches a consumer through
 * this interface or not at all.
 *
 * The storage returns the records the way they lie: every language of every described field, without
 * choosing one and without substituting the phrase of the product for a language nobody filled in.
 * Choosing the language and remembering the answer belongs to
 * {@see \Bitrix\Crm\V2\Internal\Service\SystemField\DescriptionService}, and the reason is not the
 * layering alone: the panel of languages shows an administrator the texts as they are, which a choice
 * made down here would have made impossible.
 *
 * A field nobody described is an empty set, not an error.
 *
 * @internal
 */
interface DescriptionRepositoryInterface
{
	/**
	 * Every stored record of an entity type, in one query - all its pipelines and all its languages.
	 *
	 * The batch is asked for by the entity type and not by a pipeline on purpose: the service caches it
	 * under the entity type and answers both of its reads out of one batch, so a pipeline the caller is
	 * interested in is chosen on the records, the same way the language is. A record carries its
	 * pipeline in {@see FieldDescription::$categoryId}.
	 *
	 * @return FieldDescription[]
	 */
	public function getDescriptions(EntityType $entityType): array;

	/**
	 * Whether the entity type has any description at all - the cheap check that lets a reader skip the
	 * per-field work entirely.
	 */
	public function hasAnyDescription(EntityType $entityType): bool;

	/**
	 * Stores the text of one language, replacing the text this language already has. One call is one
	 * language, because a write changes only the languages an administrator edited: the languages that
	 * did not arrive keep their texts, and a full overwrite is what lets two administrators erase each
	 * other's work.
	 *
	 * The time and the author of the edit come from the record and are not stamped here, so that every
	 * language of one write shares one moment - the freshest record then stays the same one no matter
	 * in which order the languages were stored.
	 *
	 * An empty text is not stored: removing the record of a language is
	 * {@see self::deleteDescription()}. An empty code of a help article is stored as no code at all,
	 * so that "no article" has a single representation.
	 */
	public function saveDescription(FieldDescription $description): Result;

	/**
	 * Removes the record of one language of one field, which is what an emptied text means. The
	 * remaining languages of the field are not touched, and a language that was never described is the
	 * wanted state too, so a caller may ask for it repeatedly.
	 */
	public function deleteDescription(SystemFieldKey $key, int $categoryId, string $languageId): void;

	/**
	 * Removes every description of one pipeline of an entity type, in every language, for a pipeline
	 * that is being deleted. {@see FieldDescription::CATEGORY_ID_ALL} is a pipeline like any other here:
	 * it is what a caller passes when the level itself is what has to go.
	 */
	public function deleteByCategory(EntityType $entityType, int $categoryId): void;

	/**
	 * Removes every description of an entity type, for an entity type that is being deleted.
	 */
	public function deleteByEntityType(EntityType $entityType): void;
}
