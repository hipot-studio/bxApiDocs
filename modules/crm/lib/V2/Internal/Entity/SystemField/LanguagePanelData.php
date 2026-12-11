<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Entity\SystemField;

/**
 * Everything the panel of all languages of one description is drawn from (API-40).
 *
 * The two sets of texts are kept apart and never merged: $texts is what an administrator wrote, and
 * $defaultTexts is the wording the product ships. A language absent from $texts has no text of its own
 * and its row stays empty - substituting the phrase there would store the wording of the product as an
 * answer of the administrator the moment the row is sent back.
 *
 * $texts is raw, as it is stored, and encoding it belongs to whoever renders it (ALG-20).
 *
 * @internal
 */
final readonly class LanguagePanelData
{
	/**
	 * @param list<array{id: string, name: string, isBeta: bool, isCurrent: bool}> $languages active
	 *        languages of the portal, the current one first
	 * @param array<string, string> $texts `[<LID> => text]`, only the languages an administrator wrote in
	 * @param array<string, string> $defaultTexts `[<LID> => phrase]`, only the languages the product words
	 */
	public function __construct(
		public array $languages,
		public array $texts,
		public array $defaultTexts,
		public ?string $helpArticleCode,
		public int $maxLength,
	)
	{
	}

	/**
	 * @return array{
	 *     languages: list<array{id: string, name: string, isBeta: bool, isCurrent: bool}>,
	 *     texts: array<string, string>,
	 *     defaultTexts: array<string, string>,
	 *     helpArticleCode: string|null,
	 *     maxLength: int,
	 * }
	 */
	public function toArray(): array
	{
		return [
			'languages' => $this->languages,
			'texts' => $this->texts,
			'defaultTexts' => $this->defaultTexts,
			'helpArticleCode' => $this->helpArticleCode,
			'maxLength' => $this->maxLength,
		];
	}
}
