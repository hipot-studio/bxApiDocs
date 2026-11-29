<?php

namespace Bitrix\Sign\Service\HandOut;

use Bitrix\Main\ORM\Query\Filter\ConditionTree;
use Bitrix\Main\ORM\Query\Query;
use Bitrix\Sign\Item\Blank;
use Bitrix\Sign\Item\Document\Template;
use Bitrix\Sign\Item\Document\TemplateCollection;
use Bitrix\Sign\Item\Fs\File;
use Bitrix\Sign\Item\HandOut\HandOut;
use Bitrix\Sign\Repository\BlankRepository;
use Bitrix\Sign\Repository\Document\TemplateFolderRepository;
use Bitrix\Sign\Repository\Document\TemplateRepository;
use Bitrix\Sign\Repository\DocumentRepository;
use Bitrix\Sign\Type\Template\Status;
use Bitrix\Sign\Type\Template\Visibility;

/**
 * Which templates a hand-out can be made from at all.
 *
 * The answer is needed in two places at once and must be the same in both: the source of the selector
 * shows only the templates the documents can be built from (ERR-006, ERR-007 - an unfinished template
 * is not offered rather than offered and refused), and the run of the operation checks the same over
 * the identifiers that came with the request. Access rights are deliberately left out: they belong to
 * `Service\Sign\Document\Template\AccessService` and are checked by the caller next to this.
 *
 * Suitability is read off the blank of the template and holds two things: the source has to be a DOCX,
 * and it has to carry placeholders. Both stand for the same promise - the copy is filled with the data
 * of the employee - and a template that breaks either of them hands out a document nobody can use.
 */
class HandOutTemplateService
{
	/**
	 * What a blank has to carry for a filled copy to be built out of it. The signing service replaces
	 * the values inside the DOCX source of the blank and converts the result to PDF, so a blank that
	 * was uploaded as anything else - a PDF, a legacy `.doc` - has nothing to fill, and every copy of
	 * it is refused. The pair repeats `SignSafe\Helper\File::isDocxFile()` and has to follow it.
	 */
	private const FILLABLE_SOURCE_MIME = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';
	private const FILLABLE_SOURCE_EXTENSION = 'docx';

	public function __construct(
		private readonly DocumentRepository $documentRepository,
		private readonly TemplateRepository $templateRepository,
		private readonly TemplateFolderRepository $templateFolderRepository,
		private readonly BlankRepository $blankRepository,
	)
	{
	}

	/**
	 * The name of the kit the operation hands out: the folder its templates lie in.
	 *
	 * A kit is a folder and not a selection, so an operation whose templates are spread over folders -
	 * or picked outside them - has no name of its own, and the answer is null. What stands for the name
	 * in that case belongs to the caller: the archive puts the first document of the kit there (Q-4).
	 */
	public function resolveFolderTitle(HandOut $handOut): ?string
	{
		if ($handOut->templateIds === [])
		{
			return null;
		}

		$templates = $this->templateRepository->getByIds($handOut->templateIds);
		if ($templates->count() !== count($handOut->templateIds))
		{
			return null;
		}

		$folderIds = [];
		foreach ($templates as $template)
		{
			if ($template->folderId === null)
			{
				return null;
			}

			$folderIds[$template->folderId] = true;
		}

		if (count($folderIds) !== 1)
		{
			return null;
		}

		$title = trim((string)$this->templateFolderRepository->getById((int)array_key_first($folderIds))?->title);

		return $title === '' ? null : $title;
	}

	/**
	 * The condition an issuable template satisfies, written in the columns of the template table.
	 *
	 * @param string $prefix path to the template entity when the query is not over the table itself
	 *                       (`TEMPLATE.` in the queries over the folder relations)
	 */
	public function buildIssuableCondition(string $prefix = ''): ConditionTree
	{
		return Query::filter()
			->where($prefix . 'STATUS', Status::COMPLETED->toInt())
			->where($prefix . 'VISIBILITY', Visibility::VISIBLE->toInt())
			->where($prefix . 'HIDDEN', false)
		;
	}

	/**
	 * Templates of the given ones a copy can actually be built from. Besides being finished a template
	 * needs its own document: the blank of the hand-out is taken from it, and without it every position
	 * of the operation would wait in the queue until the term of the operation ran out.
	 */
	public function filterIssuable(TemplateCollection $templates): TemplateCollection
	{
		$finished = [];
		foreach ($templates as $template)
		{
			if ($template->id !== null && $this->isFinished($template))
			{
				$finished[] = $template;
			}
		}

		if ($finished === [])
		{
			return new TemplateCollection();
		}

		$blankIdsByTemplate = $this->loadBlankIdsByTemplate(
			array_map(static fn(Template $template): int => (int)$template->id, $finished),
		);
		$fillableBlankIds = $this->filterFillableBlanks(array_values($blankIdsByTemplate));

		$issuable = array_filter(
			$finished,
			static function (Template $template) use ($blankIdsByTemplate, $fillableBlankIds): bool {
				$blankId = $blankIdsByTemplate[(int)$template->id] ?? null;

				return $blankId !== null && isset($fillableBlankIds[$blankId]);
			},
		);

		return new TemplateCollection(...array_values($issuable));
	}

	public function isFinished(Template $template): bool
	{
		return $template->status === Status::COMPLETED
			&& $template->visibility === Visibility::VISIBLE
			&& !$template->hidden
		;
	}

	/**
	 * The blank every template of the list hands its copies out from. A template without a document of
	 * its own is absent from the answer: the blank of the hand-out is taken from that document, and
	 * there is nothing to build a copy from without it.
	 *
	 * @param list<int> $templateIds
	 *
	 * @return array<int, int> template id => blank id
	 */
	private function loadBlankIdsByTemplate(array $templateIds): array
	{
		$found = [];
		foreach ($this->documentRepository->getByTemplateIds(...$templateIds) as $document)
		{
			if ($document->templateId !== null && $document->blankId !== null)
			{
				$found[$document->templateId] = $document->blankId;
			}
		}

		return $found;
	}

	/**
	 * Of the blanks given, the ones a filled copy can be built from.
	 *
	 * A blank whose files the portal does not hold is let through: the copy is built on the signing
	 * service, which keeps files of its own, and a blank cleaned up on this side can still be whole
	 * over there. Only a blank the portal can positively see is not a fillable source is refused -
	 * a wrong refusal takes a working template away from the officer, while a wrong admission is
	 * caught by the service and named in the summary of the operation.
	 *
	 * @param list<int> $blankIds
	 *
	 * @return array<int, true>
	 */
	private function filterFillableBlanks(array $blankIds): array
	{
		$blankIds = array_values(array_unique(array_filter($blankIds, static fn(int $id): bool => $id > 0)));
		if ($blankIds === [])
		{
			return [];
		}

		$fillable = [];
		foreach ($this->blankRepository->getByIds($blankIds)->toArray() as $blank)
		{
			if ($blank->id !== null && $this->carriesPlaceholders($blank) && $this->hasFillableSource($blank))
			{
				$fillable[$blank->id] = true;
			}
		}

		return $fillable;
	}

	/**
	 * A blank without a single placeholder has nothing for the data of an employee to land in: every
	 * copy of it comes out the same for everybody, and the one who asked for the hand-out learns that
	 * from nowhere - the operation ends as a success and the recipient opens a document that was never
	 * filled. Such a template is not offered rather than offered and handed out empty, the same way an
	 * unfinished one is not offered (ERR-006, ERR-007).
	 */
	private function carriesPlaceholders(Blank $blank): bool
	{
		return $blank->hasPlaceholders;
	}

	private function hasFillableSource(Blank $blank): bool
	{
		$files = $blank->fileCollection?->toArray() ?? [];
		if ($files === [])
		{
			return true;
		}

		foreach ($files as $file)
		{
			if ($this->isFillableSource($file))
			{
				return true;
			}
		}

		return false;
	}

	private function isFillableSource(File $file): bool
	{
		if ($file->type === self::FILLABLE_SOURCE_MIME)
		{
			return true;
		}

		return mb_strtolower((string)pathinfo((string)$file->name, PATHINFO_EXTENSION))
			=== self::FILLABLE_SOURCE_EXTENSION
		;
	}
}
