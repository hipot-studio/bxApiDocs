<?php

declare(strict_types=1);

namespace Bitrix\Lists\Internal\Integration\UI\FileUploader;

use Bitrix\Bizproc\Controller\File;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Loader;
use Bitrix\Main\UI\Viewer\ItemAttributes;
use Bitrix\Main\Web\Uri;
use Bitrix\UI\FileUploader\FileInfo;
use Bitrix\UI\FileUploader\PreviewImage;

/**
 * The metadata a tile of an already attached file is drawn by, handed to the uploader instead of letting it load
 * the file: the uploader controllers own no persistent file, so the load would be refused.
 *
 * Links go the way the legacy control serves the file, so the tile widens the circle of access for nobody.
 */
final class FileTileMetadata
{
	// the legacy control shows the file itself as a preview only below this size, see Field::renderFieldByTypeF
	private const PREVIEW_MAX_SIZE = 2024000;

	/**
	 * @param array $field Field of the element form: IBLOCK_ID, SECTION_ID, ELEMENT_ID, FIELD_ID, SOCNET_GROUP_ID.
	 * @param string $listFileUrl Url template of the lists.file component; empty gives a tile without links,
	 *   since the direct link to the upload directory is served to anybody.
	 * @return array Empty when the file does not exist.
	 */
	public static function forElementFile(int $fileId, array $field, string $listFileUrl): array
	{
		$fileInfo = self::getFileInfo($fileId);
		if ($fileInfo === null)
		{
			return [];
		}

		$url = $listFileUrl !== '' ? self::buildListFileUrl($fileId, $field, $listFileUrl) : null;

		$viewerUrl = null;
		if ($url !== null)
		{
			$viewerUri = new Uri($url);
			$viewerUri->deleteParams(['download']);
			$viewerUrl = $viewerUri->getUri();
		}

		return self::build($fileInfo, $url, $viewerUrl);
	}

	/**
	 * @return array Empty when the file does not exist.
	 */
	public static function forBizprocFile(int $fileId): array
	{
		$fileInfo = self::getFileInfo($fileId);
		if ($fileInfo === null || !Loader::includeModule('bizproc'))
		{
			return [];
		}

		// relative on purpose: an absolute link would carry the host of the `main/server_name` setting
		// instead of the one the page was opened by
		$url = File::getPublicLink($fileId, false);

		return self::build($fileInfo, $url, $url);
	}

	/**
	 * The link CListFile::GetImgSrc gives for a url template. CListFile itself is not used: its constructor reads
	 * b_file once more, and without the cache of b_file that is one more query per file.
	 */
	private static function buildListFileUrl(int $fileId, array $field, string $listFileUrl): string
	{
		$elementId = (int)($field['ELEMENT_ID'] ?? 0);
		$socnetGroupId = (int)($field['SOCNET_GROUP_ID'] ?? 0);
		$url = str_replace(
			['#list_id#', '#section_id#', '#element_id#', '#field_id#', '#file_id#', '#group_id#'],
			[
				(int)($field['IBLOCK_ID'] ?? 0),
				(int)($field['SECTION_ID'] ?? 0),
				$elementId,
				(string)($field['FIELD_ID'] ?? ''),
				$fileId,
				$socnetGroupId > 0 ? $socnetGroupId : '',
			],
			$listFileUrl,
		);
		$uri = new Uri($url);
		$uri->addParams([
			'ncc' => 'y',
			'download' => 'y',
		]);

		$esd = self::getDiskQuickAccessScope($fileId, 'list_element_' . $elementId);
		if ($esd !== null)
		{
			$uri->addParams(['_esd' => $esd]);
		}

		return $uri->getUri();
	}

	private static function getDiskQuickAccessScope(int $fileId, string $scope): ?string
	{
		if (!Loader::includeModule('disk'))
		{
			return null;
		}

		$scopeTokenService = ServiceLocator::getInstance()->get('disk.scopeTokenService');
		if (!isset($scopeTokenService))
		{
			return null;
		}

		$scopeTokenService->grantAccessToScope($scope);

		return $scopeTokenService->getEncryptedScopeForObject($fileId, $scope);
	}

	private static function getFileInfo(int $fileId): ?FileInfo
	{
		if ($fileId <= 0 || !Loader::includeModule('ui'))
		{
			return null;
		}

		$fileInfo = FileInfo::createFromBFile($fileId);

		// a filled name tells the uploader the file is loaded already
		return ($fileInfo === null || $fileInfo->getName() === '') ? null : $fileInfo;
	}

	private static function build(FileInfo $fileInfo, ?string $downloadUrl, ?string $viewerUrl): array
	{
		$metadata = [
			'serverFileId' => $fileInfo->getFileId(),
			'name' => $fileInfo->getName(),
			'size' => $fileInfo->getSize(),
			'type' => $fileInfo->getContentType(),
		];

		if ($downloadUrl !== null)
		{
			$metadata['downloadUrl'] = $downloadUrl;
		}

		if ($fileInfo->isImage())
		{
			$metadata['width'] = $fileInfo->getWidth();
			$metadata['height'] = $fileInfo->getHeight();

			if ($viewerUrl !== null && $fileInfo->getSize() < self::PREVIEW_MAX_SIZE)
			{
				$preview = PreviewImage::getSize($fileInfo);
				$metadata['serverPreviewUrl'] = $viewerUrl;
				$metadata['serverPreviewWidth'] = $preview->getWidth();
				$metadata['serverPreviewHeight'] = $preview->getHeight();
			}
		}

		if ($viewerUrl !== null)
		{
			$metadata['viewerAttrs'] = self::buildViewerAttributes($fileInfo, $viewerUrl);
		}

		return $metadata;
	}

	private static function buildViewerAttributes(FileInfo $fileInfo, string $url): array
	{
		$fileData = [
			'ID' => $fileInfo->getFileId(),
			'CONTENT_TYPE' => $fileInfo->getContentType(),
			'ORIGINAL_NAME' => $fileInfo->getName(),
			'WIDTH' => $fileInfo->getWidth(),
			'HEIGHT' => $fileInfo->getHeight(),
			'FILE_SIZE' => $fileInfo->getSize(),
		];

		return ItemAttributes::buildByFileData($fileData, $url)
			->setTitle($fileInfo->getName())
			->toDataSet()
		;
	}
}
