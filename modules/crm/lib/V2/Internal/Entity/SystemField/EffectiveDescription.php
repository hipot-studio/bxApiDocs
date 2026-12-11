<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Entity\SystemField;

/**
 * The description a surface shows next to the title of a system field: the text that won the priority
 * of {@see \Bitrix\Crm\V2\Internal\Service\SystemField\FieldDescriptionResolver}, and where it came
 * from.
 *
 * $text is raw - it is handed over the way it was typed or worded, and encoding it belongs to whoever
 * renders it. Every surface encodes it differently (the hint of a card is html, the hint of a column of
 * a list is not), so a text encoded here would reach one of them twice encoded.
 *
 * An empty text is never carried: a field whose description resolves to nothing is absent from the
 * answer instead, or an empty hint would take the title of the field away from the reader.
 *
 * $helpArticleCode is the code of an article of the help and never an address: an arbitrary url is not
 * something a consumer may put into an href. A phrase of the product carries none - the link "read
 * more" belongs to the text an administrator wrote.
 *
 * $isCustom tells the two sources apart: `true` - the text of an administrator, `false` - the phrase
 * the product ships. A surface that shows them alike still needs the difference, because only the text
 * of an administrator is what the form of the settings edits.
 *
 * @internal
 */
final readonly class EffectiveDescription
{
	public function __construct(
		public string $text,
		public ?string $helpArticleCode,
		public bool $isCustom,
	)
	{
	}
}
