<?php

declare(strict_types=1);

namespace Bitrix\Lists\Internal\Integration\UI\FileUploader;

use Bitrix\Main\HttpRequest;
use Bitrix\Main\Loader;
use Bitrix\Main\Security\Sign\BadSignatureException;
use Bitrix\UI\FileUploader\ControllerResolver;
use Bitrix\UI\FileUploader\PendingFile;
use Bitrix\UI\FileUploader\PendingFileCollection;
use Bitrix\UI\FileUploader\Uploader;

Loader::requireModule('ui');

/**
 * Turns the posted values of a file tile of an element field into the value the legacy file input gives iblock.
 *
 * A token becomes the file array of its temporary file, so iblock saves the file itself exactly as an uploaded one.
 * A number is taken only as a current value of the field: any other file of the portal is never bound.
 * The temporary files stay pending; the caller removes them once the element is saved.
 */
final class ElementFileValueResolver
{
	// the file array $_FILES gives for an input left empty: iblock keeps the value from the database
	private const EMPTY_FILE = [
		'name' => '',
		'type' => '',
		'tmp_name' => '',
		'error' => UPLOAD_ERR_NO_FILE,
		'size' => 0,
	];
	private const DELETE_MARK = ['del' => 'Y'];
	private const NEW_VALUE_PREFIX = 'n';
	private const CONTROLLER_NAME = 'lists.infrastructure.fileUploader.elementFieldUploaderController';

	private PendingFileCollection $pendingFiles;

	public function __construct()
	{
		$this->pendingFiles = new PendingFileCollection();
	}

	public static function hasTile(HttpRequest|array $post, string $key): bool
	{
		$markers =
			$post instanceof HttpRequest
				? $post->getPost(FileTileRenderer::MARKER_NAME)
				: ($post[FileTileRenderer::MARKER_NAME] ?? null)
		;

		return is_array($markers) && ($markers[$key] ?? null) === 'Y';
	}

	/**
	 * @param mixed $posted The value of LISTS_FILE_TILE_VALUE[<fieldId>]: tokens and ids of b_file.
	 * @param array $currentValues Current values of the property: [valueId => fileId].
	 * @param int $sectionId The section the tile of a new element was drawn for, not the one chosen in the form.
	 * @return array Property value in the format of CFile::ConvertFilesToPost: every current value is kept or marked
	 *   for deletion, new files follow under the keys n0, n1...
	 */
	public function resolveProperty(
		int $iBlockId,
		int $elementId,
		string $fieldId,
		mixed $posted,
		array $currentValues,
		int $sectionId = 0,
	): array
	{
		[$fileIds, $tokens] = self::splitPosted($posted);
		$isMultiple = $this->isMultipleProperty($iBlockId, $fieldId);
		$newFiles = $this->resolveTokens($iBlockId, $elementId, $sectionId, $fieldId, $tokens, $isMultiple ? null : 1);
		// a single value holds one file only: the new one replaces the current
		$keepsCurrent = $isMultiple || empty($newFiles);

		$result = [];
		foreach ($currentValues as $valueId => $fileId)
		{
			$isKept = $keepsCurrent && in_array((int)$fileId, $fileIds, true);
			$result[$valueId] = ['VALUE' => $isKept ? self::EMPTY_FILE : self::EMPTY_FILE + self::DELETE_MARK];
		}

		foreach (array_values($newFiles) as $index => $file)
		{
			$result[self::NEW_VALUE_PREFIX . $index] = ['VALUE' => $file];
		}

		return $result;
	}

	/**
	 * @param mixed $posted The value of LISTS_FILE_TILE_VALUE[<fieldId>]: a token or the id of the current file.
	 * @param int $sectionId The section the tile of a new element was drawn for, not the one chosen in the form.
	 * @return array The file array of a new file, the current one marked for deletion or an empty file array
	 *   that keeps the value from the database.
	 */
	public function resolvePicture(
		int $iBlockId,
		int $elementId,
		string $fieldId,
		mixed $posted,
		?int $currentFileId,
		int $sectionId = 0,
	): array
	{
		[$fileIds, $tokens] = self::splitPosted($posted);
		$newFiles = $this->resolveTokens($iBlockId, $elementId, $sectionId, $fieldId, $tokens, 1);
		if (!empty($newFiles))
		{
			// iblock scales a picture in place, while the stored file may be shared by the duplicate control
			return reset($newFiles) + ['COPY_FILE' => 'Y'];
		}

		$hasCurrent = $currentFileId !== null && $currentFileId > 0;
		if ($hasCurrent && !in_array($currentFileId, $fileIds, true))
		{
			return self::EMPTY_FILE + self::DELETE_MARK;
		}

		return self::EMPTY_FILE;
	}

	/**
	 * Temporary files the resolved values are made of.
	 */
	public function getPendingFiles(): PendingFileCollection
	{
		return $this->pendingFiles;
	}

	/**
	 * @return array[] File arrays of the temporary files in the posted order.
	 */
	private function resolveTokens(
		int $iBlockId,
		int $elementId,
		int $sectionId,
		string $fieldId,
		array $tokens,
		?int $limit = null,
	): array
	{
		if (empty($tokens))
		{
			return [];
		}

		// a token is signed for the options of its controller, so a file of another field or element is not found
		$controller = ControllerResolver::createController(self::CONTROLLER_NAME, [
			'iBlockId' => $iBlockId,
			'elementId' => $elementId,
			'sectionId' => $sectionId,
			'fieldId' => $fieldId,
		]);
		if ($controller === null)
		{
			return [];
		}

		$uploader = new Uploader($controller);

		$files = [];
		foreach ($tokens as $token)
		{
			$pendingFile = self::findPendingFile($uploader, $token);
			if ($pendingFile === null)
			{
				continue;
			}

			$file = \CFile::MakeFileArray($pendingFile->getFileId());
			if (!is_array($file))
			{
				continue;
			}
			// the saved copy gets its own external id, the temporary file is removed after the save
			unset($file['external_id']);

			$files[] = $file;
			$this->pendingFiles->add($pendingFile);

			if ($limit !== null && count($files) >= $limit)
			{
				break;
			}
		}

		return $files;
	}

	/**
	 * A posted token may be anything: a signature the signer cannot even read names no file either.
	 */
	private static function findPendingFile(Uploader $uploader, string $token): ?PendingFile
	{
		try
		{
			$pendingFile = $uploader->getPendingFiles([$token])->get($token);
		}
		catch (BadSignatureException)
		{
			return null;
		}

		return $pendingFile?->getFileId() !== null ? $pendingFile : null;
	}

	private function isMultipleProperty(int $iBlockId, string $fieldId): bool
	{
		if (!preg_match('/^PROPERTY_(\d+)$/', $fieldId, $match) || !Loader::includeModule('iblock'))
		{
			return false;
		}

		$property = \CIBlockProperty::GetPropertyArray((int)$match[1], $iBlockId);

		return is_array($property) && ($property['MULTIPLE'] ?? null) === 'Y';
	}

	/**
	 * @return array{0: int[], 1: string[]} Ids of b_file and tokens of temporary files.
	 */
	private static function splitPosted(mixed $posted): array
	{
		$fileIds = [];
		$tokens = [];
		foreach (is_array($posted) ? $posted : [$posted] as $value)
		{
			if (is_int($value) || (is_string($value) && preg_match('/^[0-9]+$/D', $value) === 1))
			{
				$fileIds[] = (int)$value;
			}
			elseif (is_string($value) && $value !== '')
			{
				$tokens[] = $value;
			}
		}

		return [$fileIds, array_values(array_unique($tokens))];
	}
}
