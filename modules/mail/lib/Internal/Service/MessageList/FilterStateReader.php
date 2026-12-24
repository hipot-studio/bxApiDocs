<?php

declare(strict_types=1);

namespace Bitrix\Mail\Internal\Service\MessageList;

use Bitrix\Mail\Helper\MailboxDirectoryHelper;
use Bitrix\Mail\Internals\UserLabelTable;
use Bitrix\Main\UI\Filter\Options;

/**
 * Reads the screen filter from the saved options or from criteria already normalized by the caller.
 */
class FilterStateReader
{
	/**
	 * Fields that say where the list stands rather than what was looked for in it: the folder of a
	 * preset, the folder set of the all mail mode, the section of the favorites and the marks Options
	 * leaves on its own answer. `FILTER_APPLIED` is among them on purpose - the pinned folder preset
	 * carries it on every page of the inbox, so it names no choice of the reader.
	 */
	private const STRUCTURAL_FIELDS = [
		'DIR',
		'MD5_DIRS',
		'EXCLUDE_MD5_DIRS',
		'IS_FAVORITE',
		'FILTER_APPLIED',
		'PRESET_ID',
		'FILTER_ID',
	];

	public function read(ScreenContext $context, MailboxDirectoryHelper $dirsHelper): FilterState
	{
		$filterData = $this->applyFavoritesSection($this->readMessageFilter($context, $dirsHelper), $context);

		$labelId = is_scalar($filterData['LABEL_ID'] ?? null) ? (int)$filterData['LABEL_ID'] : 0;
		$label = $context->labelsEnabled && $labelId > 0
			? UserLabelTable::getRow([
				'select' => ['ID'],
				'filter' => [
					'=ID' => $labelId,
					'=USER_ID' => $context->userId,
					'@MAILBOX_ID' => array_merge([0], $context->getMailboxIdsForFilter()),
				],
			])
			: null
		;
		$sanitizedFilterData = self::sanitizeLabelFilter(
			$filterData,
			$label ? [(int)$label['ID']] : [],
			$context->labelsEnabled && !$context->isAllMailMode ? $dirsHelper : null,
		);
		$labelFilterDropped = $context->labelsEnabled && self::isLabelFilterDropped($filterData, $sanitizedFilterData);
		$filterData = $sanitizedFilterData;

		$currentDir = isset($filterData['DIR']) && is_scalar($filterData['DIR'])
			? (string)$filterData['DIR']
			: ''
		;

		// the section spans every folder of the mailboxes, so the folder set of the mode gives way to it
		if ($context->isAllMailMode && !$context->isFavoritesSection())
		{
			$filterData = $this->applyAllMailMode($filterData, $context);
		}

		return new FilterState(
			$filterData,
			$currentDir,
			$this->isNarrowed($filterData, $context),
			$labelFilterDropped,
		);
	}

	public static function isLabelFilterDropped(array $before, array $after): bool
	{
		return !empty($before['LABEL_ID']) && !array_key_exists('LABEL_ID', $after);
	}

	/** @param int[] $labelIds Labels available to the reader in the current mailbox scope. */
	public static function sanitizeLabelFilter(
		array $filterData,
		array $labelIds,
		?MailboxDirectoryHelper $dirsHelper = null,
	): array
	{
		$value = $filterData['LABEL_ID'] ?? '';
		if ($value === '' || $value === null)
		{
			return $filterData;
		}

		$labelId = is_scalar($value) ? (int)$value : 0;
		if ($labelId > 0 && in_array($labelId, $labelIds, true))
		{
			return $filterData;
		}

		unset($filterData['LABEL_ID']);
		$dir = $filterData['DIR'] ?? '';
		if ($dirsHelper !== null && (!is_scalar($dir) || (string)$dir === ''))
		{
			$filterData['DIR'] = (string)$dirsHelper->getDefaultDirPath(true);
			$filterData['FILTER_APPLIED'] = 'Y';
		}

		return $filterData;
	}

	/**
	 * Whether anything besides the folder the reader stands in narrows the list. Read on every page
	 * rather than rendered once by the screen: applying a filter and dropping it both reload the list
	 * without reloading the screen, and a flag taken at the moment of mounting would keep saying what
	 * was true then. The favorites section is entered with no folder, so a folder in it was picked by
	 * the reader.
	 */
	private function isNarrowed(array $filterData, ScreenContext $context): bool
	{
		$structuralFields = $context->isFavoritesSection()
			? array_diff(self::STRUCTURAL_FIELDS, ['DIR'])
			: self::STRUCTURAL_FIELDS
		;

		foreach ($filterData as $field => $value)
		{
			if (in_array($field, $structuralFields, true))
			{
				continue;
			}

			if (is_array($value) ? $value !== [] : trim((string)$value) !== '')
			{
				return true;
			}
		}

		return false;
	}

	public function readDraftCriteria(ScreenContext $context): DraftCriteria
	{
		$filterData = $this->storeRequestAndReadFilter($context, $context->filterPresets);

		return new DraftCriteria(
			search: is_string($filterData['FIND'] ?? null) ? trim($filterData['FIND']) : '',
			recipient: is_string($filterData['RECIPIENT'] ?? null)
				? mb_strtolower(trim($filterData['RECIPIENT']))
				: '',
			hasAttachments: match ($filterData['ATTACHMENTS'] ?? null)
			{
				'Y' => true,
				'N' => false,
				default => null,
			},
		);
	}

	/**
	 * A rendered screen or a controller reading a tab's snapshot may already have the criteria.
	 * Otherwise Options resolves the pinned preset out of the screen's declaration.
	 */
	private function readMessageFilter(ScreenContext $context, MailboxDirectoryHelper $dirsHelper): array
	{
		if ($context->savedFilter !== null)
		{
			return $context->savedFilter;
		}

		return $this->storeRequestAndReadFilter(
			$context,
			(new FilterPresetsDeclaration())->build($dirsHelper, $context->isAllMailMode),
		);
	}

	/**
	 * Options::getFilter() first writes the filter of the request into the saved settings and only
	 * then answers with them, so the field declaration decides what is stored as well as what is
	 * read - an empty one overwrites the settings with emptiness.
	 */
	private function storeRequestAndReadFilter(ScreenContext $context, array $presets): array
	{
		return (new Options($context->filterId, $presets))
			->getFilter($context->filterFields)
		;
	}

	/**
	 * The section is addressed by the screen marker only; a saved IS_FAVORITE would revive it. The folders
	 * of the section are no field of the state: the list asks the filter for them by the folder map.
	 */
	private function applyFavoritesSection(array $filterData, ScreenContext $context): array
	{
		unset($filterData['IS_FAVORITE']);

		if (!$context->isFavoritesSection())
		{
			return $filterData;
		}

		// a label is a section of its own, so it gives way to this one
		unset($filterData['LABEL_ID']);

		// the folder picked in the filter narrows the section; the all mail screen has no such field, so a
		// folder there is a leftover of the saved settings
		if ($context->isAllMailMode)
		{
			unset($filterData['DIR']);
		}

		$filterData['IS_FAVORITE'] = 'Y';
		// no preset carries the section, so MessageFilter has to be told the filter is applied
		$filterData['FILTER_APPLIED'] = 'Y';

		return $filterData;
	}

	/**
	 * FILTER_APPLIED is forced so MessageFilter processes MD5_DIRS: the dir set is per-user and built
	 * at runtime, so no static preset can carry the flag for the all mail mode.
	 */
	private function applyAllMailMode(array $filterData, ScreenContext $context): array
	{
		unset($filterData['DIR']);

		$filterData['MD5_DIRS'] = MailboxDirectoryHelper::getSyncDirsMd5ForMailboxes(
			$context->getMailboxIdsForFilter(),
		);
		$filterData['FILTER_APPLIED'] = 'Y';

		return $filterData;
	}
}
