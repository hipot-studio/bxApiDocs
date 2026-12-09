<?php

declare(strict_types=1);

namespace Bitrix\Lists\Internal\Integration\UI\FileUploader;

use Bitrix\Lists\Api\Service\ServiceFactory\ProcessService;
use Bitrix\Main\Loader;

/**
 * Decides where the tile file uploader replaces the legacy file control of a process form.
 *
 * The editability rule repeats the SHOW / READ calculation of Field::prepareFieldDataForEditForm,
 * so the uploader never accepts files for a field the form renders hidden or read-only.
 */
final class FileFieldEditability
{
	private const PICTURE_FIELDS = ['PREVIEW_PICTURE', 'DETAIL_PICTURE'];

	public static function isTileContext(string $iBlockTypeId, int $socnetGroupId): bool
	{
		return
			$iBlockTypeId !== ''
			&& $iBlockTypeId === ProcessService::getIBlockTypeId()
			&& $socnetGroupId === 0
			&& Loader::includeModule('ui')
			&& Loader::includeModule('bizproc');
	}

	/**
	 * @param array $field Field description from CList::getFields().
	 */
	public static function isFileField(string $fieldId, array $field): bool
	{
		if (in_array($fieldId, self::PICTURE_FIELDS, true))
		{
			return true;
		}

		return ($field['PROPERTY_TYPE'] ?? null) === 'F';
	}

	/**
	 * @param array $field Field description from CList::getFields().
	 */
	public static function isEditableInForm(array $field, int $elementId): bool
	{
		$settings = is_array($field['SETTINGS'] ?? null) ? $field['SETTINGS'] : [];

		if ($elementId > 0)
		{
			$show = $settings['SHOW_EDIT_FORM'] ?? null;
			$readOnly = $settings['EDIT_READ_ONLY_FIELD'] ?? null;
		}
		else
		{
			$show = $settings['SHOW_ADD_FORM'] ?? null;
			$readOnly = $settings['ADD_READ_ONLY_FIELD'] ?? null;
		}

		$show = empty($show) ? 'Y' : $show;
		$readOnly = empty($readOnly) ? 'N' : $readOnly;

		return $show !== 'N' && $readOnly !== 'Y';
	}
}
