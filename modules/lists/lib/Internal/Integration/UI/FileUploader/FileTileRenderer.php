<?php

declare(strict_types=1);

namespace Bitrix\Lists\Internal\Integration\UI\FileUploader;

use Bitrix\Main\UI\Extension;
use Bitrix\Main\Web\Json;
use Bitrix\UI\FileUploader\UploaderController;

/**
 * The container of a process form the lists.element.file-field extension mounts the tile uploader into.
 */
final class FileTileRenderer
{
	public const TEST_ID = 'lists-file-field';
	public const MARKER_NAME = 'LISTS_FILE_TILE';
	public const VALUE_NAME = 'LISTS_FILE_TILE_VALUE';

	private const EXTENSION = 'lists.element.file-field';
	private const MARKER_ROLE = 'lists-file-field-marker';

	/**
	 * @param string $key FIELD_ID of an element field or bizproc<templateId>_<code> of a workflow file.
	 * @param array[] $files Tile metadata from FileTileMetadata or ['serverFileId' => <token>]; empty ones are skipped.
	 * @param string|null $label The visible label of the field the client names the file panel after.
	 */
	public static function render(
		string $key,
		UploaderController $controller,
		bool $multiple,
		bool $required,
		bool $readonly,
		array $files,
		?string $label = null,
	): string
	{
		Extension::load(self::EXTENSION);
		Extension::load('ui.viewer');

		$config = [
			'controller' => $controller->getName(),
			'controllerOptions' => $controller->getOptions(),
			// the brackets of a multiple field are appended by the uploader itself
			'hiddenFieldName' => self::VALUE_NAME . '[' . $key . ']',
			'multiple' => $multiple,
			'required' => $required,
			'readonly' => $readonly,
			'testId' => self::TEST_ID,
			'files' => array_values(array_filter($files, static fn($file): bool => is_array($file) && $file !== [])),
		];

		// the label stays out of the controller options: they salt the signature of the uploader tokens
		$label = trim($label ?? '');
		if ($label !== '')
		{
			$config['label'] = $label;
		}

		$keyHtml = htmlspecialcharsbx($key);
		$configHtml = htmlspecialcharsbx(Json::encode($config));
		$testIdHtml = htmlspecialcharsbx(self::TEST_ID);

		// the server accepts the tile values of the field only by this marker, so a read-only tile sends none;
		// the extension enables it once the tile is mounted, otherwise the save would take the field as emptied
		$markerHtml = $readonly
			? ''
			: '<input type="hidden" name="' . self::MARKER_NAME . '[' . $keyHtml . ']" value="Y"'
				. ' data-role="' . self::MARKER_ROLE . '" disabled>'
		;

		// a composite frame inserts the markup after the extension has loaded and its ready handler has run,
		// so the container asks for the mount itself; the mount is idempotent
		$mountScript =
			'<script>BX.ready(function() {'
			. ' BX.Lists?.Element?.FileField?.mountFileFields(document); });</script>'
		;

		return
			'<div data-role="lists-file-field" data-field-key="' . $keyHtml . '"'
			. ' data-testid="' . $testIdHtml . '" data-config="' . $configHtml . '">'
			. $markerHtml
			. $mountScript
			. '</div>'
		;
	}
}
