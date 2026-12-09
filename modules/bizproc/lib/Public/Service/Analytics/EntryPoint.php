<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Service\Analytics;

/**
 * Where an editor of templates was opened from: the value of the from parameter of a link into an editor.
 * Document, Note and Direct also name an opening the link of which carries no from.
 */
enum EntryPoint: string
{
	case Templates = 'templates';
	case StartList = 'start-list';
	case Agents = 'agents';
	case LegacyEditor = 'legacy-editor';
	case Robots = 'robots';
	case Admin = 'admin';
	case Journal = 'journal';
	case Document = 'document';
	case Note = 'note';
	case PublicationRequest = 'publication-request';
	case Direct = 'direct';

	/**
	 * Returns the entry point of an opening: a known from wins, an unknown one counts as absent; without it
	 * the parameters of a document mean Document, then a note id means Note, and nothing at all means Direct.
	 *
	 * @param mixed $from the from parameter of the request as it came
	 * @param bool $hasDocumentParams
	 * @param bool $hasNoteId
	 * @return self
	 */
	public static function resolve(mixed $from, bool $hasDocumentParams, bool $hasNoteId): self
	{
		$known = is_string($from) ? self::tryFrom($from) : null;
		if ($known !== null)
		{
			return $known;
		}

		if ($hasDocumentParams)
		{
			return self::Document;
		}

		return $hasNoteId ? self::Note : self::Direct;
	}
}
