<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\SystemField\Command;

use Bitrix\Crm\V2\Public\EntityType;

/**
 * Writes the description of one system field in the languages the command carries.
 *
 * **Only the languages that arrived are touched.** A language the command says nothing about keeps the
 * text it has: a full overwrite is what makes the existing setting of the user fields lose languages
 * and lets two administrators erase each other's work, and it is exactly what this command must not do.
 *
 * **An empty text of a language removes the description of that language**, and does not store an empty
 * string - "no description" has one representation, an absent record. Taking the description of the
 * field away entirely is $removeEveryLanguage and not a set of empty texts: only a client holding every
 * language of the storage could spell that set, and neither the form nor a surface holds one.
 *
 * A `null` $categoryId addresses the level "all pipelines" - the only level the first iteration writes;
 * a pipeline of its own is addressed by its identifier, and the two differ in nothing but this value.
 *
 * $fieldName is a name of any layer CRM speaks: the handler brings it to the canonical one through the
 * guard ({@see \Bitrix\Crm\V2\Internal\Service\SystemField\SystemFieldGuard}), so a surface does not
 * have to know which dictionary its name comes from.
 *
 * @internal
 */
final readonly class SaveDescriptionCommand
{
	/**
	 * @param array<string, string> $textsByLanguage `[<LID> => text]` of the changed languages only; an
	 *        empty text removes the description of its language.
	 * @param string|null $helpArticleCode the article of the link "read more": `null` leaves the article
	 *        the field has, an empty string takes it away. The code is one per field and is written into
	 *        every language row the command touches - the column lives in a row because a row is per
	 *        language, while different articles per language is not something the product asked for. A
	 *        command carrying no text touches no language of its own, and then the article goes into
	 *        every language the field is already described in: an administrator who changed the link
	 *        alone changed it for the field, not for a language they did not edit.
	 * @param bool $removeEveryLanguage takes the description of the field off in every language of the
	 *        level, whatever $textsByLanguage and $helpArticleCode carry. This is the item of the form
	 *        switched off and the reset of the hint on every language, and it is a command of its own
	 *        rather than a set of emptied texts: a client names the languages it was opened for, and the
	 *        ones it cannot name would stay in the storage and go on being handed to every reader by the
	 *        chain of the languages.
	 */
	public function __construct(
		public EntityType $entityType,
		public ?int $categoryId,
		public string $fieldName,
		public array $textsByLanguage,
		public ?string $helpArticleCode = null,
		public bool $removeEveryLanguage = false,
	)
	{
	}
}
