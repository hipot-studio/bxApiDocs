<?php

namespace Bitrix\Crm\Service\Display\Field;

use Bitrix\Crm\Service\Container;
use Bitrix\Crm\Service\Display\Options;
use Bitrix\Crm\Service\Factory;
use Bitrix\Crm\Settings\LayoutSettings;
use Bitrix\Crm\UserField\FileViewer;
use Bitrix\Main\Loader;
use Bitrix\Main\UI\Extension;
use Bitrix\Main\UI\Viewer\ItemAttributes;
use Bitrix\Mobile\UI\File;

class FileField extends BaseLinkedEntitiesField
{
	public const TYPE = 'file';

	protected const VALUE_TYPE_FILE = 'file';
	protected const VALUE_TYPE_IMAGE = 'image';
	private const PERSON_PHOTO = 'DYNAMIC_PERSON_PHOTO';
	private const PERSON_PHOTO_BATCH_SIZE = 300;

	/** @var FileViewer */
	protected $fileViewer;

	public function prepareLinkedEntities(
		array &$linkedEntities,
		$fieldValue,
		int $itemId,
		string $fieldId,
	): void
	{
		parent::prepareLinkedEntities($linkedEntities, $fieldValue, $itemId, $fieldId);
		if ($this->isPersonPhoto())
		{
			$linkedEntities[$this->getType()][self::PERSON_PHOTO][$itemId][$fieldId]
				= $linkedEntities[$this->getType()]['FIELD'][$itemId][$fieldId] ?? [];
		}
	}

	public function loadLinkedEntities(array &$linkedEntitiesValues, array $linkedEntity): void
	{
		$photoRequests = $linkedEntity[self::PERSON_PHOTO] ?? [];
		$photoFileIds = [];
		$ordinaryFileIds = [];
		foreach ($linkedEntity['FIELD'] ?? [] as $itemId => $fields)
		{
			foreach ($fields as $fieldId => $fileIds)
			{
				if (isset($photoRequests[$itemId][$fieldId]))
				{
					$photoFileIds += $fileIds;
				}
				else
				{
					$ordinaryFileIds += $fileIds;
				}
			}
		}
		$linkedEntitiesId = array_diff_key($linkedEntity['ID'] ?? [], $photoFileIds)
			+ array_intersect_key($linkedEntity['ID'] ?? [], $ordinaryFileIds);
		$fieldType = $this->getType();
		$linkedEntitiesValues[$fieldType] = [];
		if ($linkedEntitiesId !== [])
		{
			$linkedEntitiesValues[$fieldType] = Container::getInstance()
				->getFileBroker()
				->setRequiredSrc(true)
				->getBunchByIds($linkedEntitiesId)
			;
		}
		if ($photoRequests !== [])
		{
			$linkedEntitiesValues[$fieldType][self::PERSON_PHOTO] = $this->loadPersonPhotos($photoRequests);
		}
	}

	private function isPersonPhoto(): bool
	{
		return !$this->isUserField()
			&& $this->getDisplayParam(self::PERSON_PHOTO) === true;
	}

	private function loadPersonPhotos(array $requests): array
	{
		if ($requests === [])
		{
			return [];
		}

		try
		{
			$container = Container::getInstance();
			$factory = $container->getFactory($this->getEntityTypeId());
			if (!$factory instanceof Factory\Dynamic || !$factory->isPersonEnabled() || !Loader::includeModule('disk'))
			{
				return [];
			}
			$photoFields = array_filter(
				$factory->getFieldsInfo(),
				static fn(array $info): bool => ($info['SETTINGS'][self::PERSON_PHOTO] ?? null) === true
					&& ($info['TYPE'] ?? null) === self::TYPE
					&& ($info['VALUE_TYPE'] ?? null) === self::VALUE_TYPE_IMAGE,
			);
			foreach ($requests as $itemId => $fields)
			{
				$requests[$itemId] = array_intersect_key($fields, $photoFields);
				if ($requests[$itemId] === [])
				{
					unset($requests[$itemId]);
				}
			}
			$userId = $container->getUserPermissions()->getUserId();
			$photos = [];
			foreach (array_chunk(array_keys($requests), self::PERSON_PHOTO_BATCH_SIZE) as $itemIds)
			{
				$owners = [];
				foreach ($itemIds as $itemId)
				{
					$owners[] = ['typeId' => $this->getEntityTypeId(), 'itemId' => (int)$itemId];
				}
				$result = $container->getRouter()->getPersonPhotoUrls($userId, $owners, 'preview', true);
				if (!$result->isSuccess())
				{
					continue;
				}
				$descriptors = $result->getData();
				foreach ($itemIds as $itemId)
				{
					$descriptor = $descriptors[$itemId] ?? null;
					if (!is_array($descriptor))
					{
						continue;
					}
					foreach ($requests[$itemId] as $fieldId => $fileIds)
					{
						if (isset($fileIds[$descriptor['id']]))
						{
							$photos[$itemId][$fieldId] = $descriptor;
						}
					}
				}
			}

			return $photos;
		}
		catch (\Throwable)
		{
			return [];
		}
	}

	public function getFormattedValue($fieldValue, ?int $itemId = null, ?Options $displayOptions = null)
	{
		if ($displayOptions === null)
		{
			return '';
		}
		if ($this->isPersonPhoto())
		{
			return $this->getFormattedPersonPhoto($fieldValue, $itemId);
		}

		$fileViewer = new FileViewer(
			$displayOptions->getFileEntityTypeId() ?? $this->getEntityTypeId()
		);
		$this->setFileViewer($fileViewer);

		return parent::getFormattedValue($fieldValue, $itemId, $displayOptions);
	}

	private function getFormattedPersonPhoto($fieldValue, ?int $itemId): array|string
	{
		$emptyValue = $this->isMobileContext() ? [
			'config' => [
				'module' => 'crm',
				'fileInfo' => [],
				'mediaType' => self::VALUE_TYPE_IMAGE,
			],
			'value' => [],
		] : '';
		if (
			$itemId === null
			|| (!$this->isGridContext() && !$this->isKanbanContext() && !$this->isMobileContext())
		)
		{
			return $emptyValue;
		}
		$photo = $this->getLinkedEntitiesValues()[self::PERSON_PHOTO][$itemId][$this->getId()] ?? null;
		if (
			!is_array($photo)
			|| !is_scalar($fieldValue)
			|| (int)$fieldValue <= 0
			|| ($photo['id'] ?? null) !== (int)$fieldValue
			|| !is_string($photo['url'] ?? null)
			|| $photo['url'] === ''
		)
		{
			return $emptyValue;
		}
		if ($this->isMobileContext())
		{
			$emptyValue['config']['fileInfo'][$photo['id']] = $photo;
			$emptyValue['value'] = [$photo['id']];

			return $emptyValue;
		}
		$this->setWasRenderedAsHtml(true);

		return '<img src="' . htmlspecialcharsbx($photo['url']) . '" width="70" height="70" alt="">';
	}

	/**
	 * @param FileViewer $fileViewer
	 * @return $this
	 */
	public function setFileViewer(FileViewer $fileViewer): FileField
	{
		$this->fileViewer = $fileViewer;
		return $this;
	}

	/**
	 * @param $fieldValue
	 * @param int $itemId
	 * @param Options $displayOptions
	 * @return array|string
	 */
	protected function getFormattedValueForKanban($fieldValue, int $itemId, Options $displayOptions)
	{
		$this->setWasRenderedAsHtml(true);
		$displayParams = $this->getDisplayParams();
		$linkedEntitiesValues = $this->getLinkedEntitiesValues();

		$results = [];
		$fieldValue = is_array($fieldValue) ? $fieldValue : [$fieldValue];
		$groupName = 'crm-file-group-' . \Bitrix\Main\Security\Random::getString(6);

		foreach ($fieldValue as $fileId)
		{
			if (
				!isset($linkedEntitiesValues[$fileId])
				|| !is_array($linkedEntitiesValues[$fileId])
			)
			{
				continue;
			}
			$file = $linkedEntitiesValues[$fileId];

			$valueType = ($displayParams['VALUE_TYPE'] ?? null);
			$isPreviewerEnabled = LayoutSettings::getCurrent()->isFilePreviewerInKanbanAndGridEnabled();

			$fileUrl = $this->getFileUrl($file['ID'], $itemId, $displayOptions);
			if (
				$valueType === self::VALUE_TYPE_IMAGE
				|| ($this->isFileIsImage($file) && $isPreviewerEnabled)
			)
			{
				$resizedFile = \CFile::ResizeImageGet(
					$file,
					[
						'width' => 70,
						'height' => 70,
					],
					BX_RESIZE_IMAGE_PROPORTIONAL,
					true
				);

				$content = \CFile::ShowImage([
					'SRC' => $resizedFile['src'],
					'WIDTH' => $resizedFile['width'],
					'HEIGHT' => $resizedFile['height'],
				]);
			}
			else
			{
				$fileName = htmlspecialcharsbx($file['ORIGINAL_NAME'] ?? $file['FILE_NAME']);

				if ($isPreviewerEnabled)
				{
					$content = $fileName;
				}
				else
				{
					$content = '<a href="' . htmlspecialcharsbx($fileUrl) . '" target="_blank">' . $fileName . '</a>';
				}
			}

			if (!$this->isMultiple())
			{
				return $isPreviewerEnabled ? $this->getFileHtml(
					$file,
					$fileUrl,
					$content,
					$this->getTitle(),
				) : $content;
			}

			$results[] = $isPreviewerEnabled ? $this->getFileHtml(
				$file,
				$fileUrl,
				$content,
				$this->getTitle(),
				$groupName,
			) : $content;
		}

		return $results;
	}

	protected function isFileIsImage(array $file): bool
	{
		return \CFile::IsImage($file['ORIGINAL_NAME'], $file['CONTENT_TYPE']);
	}

	protected function getFileHtml(
		array $file,
		string $fileUrl,
		string $content,
		string $title,
		string $groupName = null
	): string
	{
		Extension::load('ui.viewer');

		$itemAttributes = ItemAttributes::tryBuildByFileData($file, $fileUrl);
		$itemAttributes->setTitle($title);
		$itemAttributes->setAttribute('href', '#');
		if ($groupName)
		{
			$itemAttributes->setGroupBy($groupName);
		}

		return "<a {$itemAttributes}>" . $content . '</a>';
	}

	protected function getFormattedValueForExport($fieldValue, int $itemId, Options $displayOptions): string
	{
		$results = [];
		$linkedEntitiesValues = $this->getLinkedEntitiesValues();

		if (!$this->isMultiple())
		{
			return
				isset($linkedEntitiesValues[$fieldValue])
					? \CFile::GetFileSRC($linkedEntitiesValues[$fieldValue])
					: ''
			;
		}

		foreach ($fieldValue as $fileId)
		{
			if (isset($linkedEntitiesValues[$fileId]))
			{
				$results[] = \CFile::GetFileSRC($linkedEntitiesValues[$fileId]);
			}
		}

		return implode($displayOptions->getMultipleFieldsDelimiter(), $results);
	}

	protected function getFormattedValueForMobile($fieldValue, int $itemId, Options $displayOptions): array
	{
		if (!Loader::includeModule('mobile'))
		{
			return [];
		}

		$fileInfo = [];
		$value = [];

		$isMultiple = $this->isMultiple();
		$linkedEntitiesValues = $this->getLinkedEntitiesValues();
		$displayParams = $this->getDisplayParams();
		$isImage = isset($displayParams['VALUE_TYPE']) && $displayParams['VALUE_TYPE'] === self::VALUE_TYPE_IMAGE;

		foreach ((array)$fieldValue as $fileId)
		{
			if (!empty($fileInfo) && !$isMultiple)
			{
				break;
			}

			if (!isset($linkedEntitiesValues[$fileId]) || !is_array($linkedEntitiesValues[$fileId]))
			{
				continue;
			}

			if ($isImage)
			{
				$fileInfo[$fileId] = File::loadWithPreview($fileId);
			}
			else
			{
				$fileInfo[$fileId] = $this->getPreparedFileForMobile((int)$fileId, $itemId, $displayOptions);
			}

			$value[] = $fileId;
		}

		return [
			'config' => [
				'module' => 'crm',
				'fileInfo' => $fileInfo,
				'mediaType' => $isImage ? self::VALUE_TYPE_IMAGE : self::VALUE_TYPE_FILE,
			],
			'value' => $value,
		];
	}

	/**
	 * @param int $fileId
	 * @param int $itemId
	 * @param Options $displayOptions
	 * @return array
	 */
	protected function getPreparedFileForMobile(int $fileId, int $itemId, Options $displayOptions): array
	{
		if ($file = File::loadWithPreview($fileId))
		{
			$url = $this->getFileUrl($fileId, $itemId, $displayOptions);

			return array_merge(
				$file->getInfo(),
				['url' => $url]
			);
		}

		return [];
	}

	/**
	 * @param int $fileId
	 * @param int $itemId
	 * @param Options $displayOptions
	 * @return string
	 */
	protected function getFileUrl(int $fileId, int $itemId, Options $displayOptions): string
	{
		$fileUrlTemplate = ($displayOptions->getFileUrlTemplate() ?? '');
		if ($fileUrlTemplate === '')
		{
			$url = $this->fileViewer->getUrl($itemId, $this->getId(), $fileId);
		}
		else
		{
			$url = \CComponentEngine::MakePathFromTemplate(
				$fileUrlTemplate,
				[
					'owner_id' => $itemId,
					'field_name' => $this->getId(),
					'file_id' => $fileId,
				]
			);
		}

		if (!$this->isUserField())
		{
			$url .= '&dynamic=N';
		}

		return $url;
	}
}
