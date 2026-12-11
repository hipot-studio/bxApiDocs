<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Entity\SystemField;

use Bitrix\Main\Type\DateTime;

/**
 * One stored description of a system field: the text of a single language for the field addressed by
 * $key in the pipeline $categoryId, together with the code of a help article and the authorship of
 * the last edit.
 *
 * A record is one language and not the whole description of a field: a field described in two
 * languages is two records. Which of them a reader gets is decided by
 * {@see \Bitrix\Crm\V2\Internal\Service\SystemField\DescriptionService} on the batch of records, and
 * that is what $updatedTime is stored for - the last step of that choice is the freshest text, so the
 * record has to remember when it was written. The language storage of the platform
 * (`b_user_field_lang`) carries no such mark, which is why its shape is not reused here.
 *
 * $text is raw: it is stored the way an administrator typed it, and encoding it belongs to whoever
 * renders it. An absent description is an absent record - an empty text is never stored, or "no
 * description" would have two equivalent states and the choice of the language would depend on which
 * of them a portal happens to hold.
 *
 * @internal
 */
final readonly class FieldDescription
{
	/**
	 * The pipeline-independent level of a description, and the only level the first iteration writes:
	 * the pipeline lives in the record so that a pipeline-wise cut does not become a migration.
	 *
	 * The value is the one the storage of availability means by the same level, and for the reason
	 * given there ({@see AvailabilityRule::CATEGORY_ID_ALL}): 0 is a real pipeline. Both storages have
	 * to keep saying -1, because a reader of the settings of a field takes the level of both by the
	 * same number.
	 */
	public const CATEGORY_ID_ALL = -1;

	public function __construct(
		public SystemFieldKey $key,
		public int $categoryId,
		public string $languageId,
		public string $text,
		public ?string $helpArticleCode,
		public DateTime $updatedTime,
		public int $updatedBy,
	)
	{
	}
}
