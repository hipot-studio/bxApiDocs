<?php

declare(strict_types=1);

namespace Bitrix\Lists\Infrastructure\FileUploader;

use Bitrix\Iblock\ElementTable;
use Bitrix\Iblock\SectionTable;
use Bitrix\Lists\Api\Service\ServiceFactory\AccessService;
use Bitrix\Lists\Internal\Integration\UI\FileUploader\FileFieldEditability;
use Bitrix\Lists\Service\Param;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\UI\FileUploader\CanUploadResult;
use Bitrix\UI\FileUploader\Configuration;
use Bitrix\UI\FileUploader\FileOwnershipCollection;
use Bitrix\UI\FileUploader\UploaderController;
use Bitrix\UI\FileUploader\UploaderError;
use Bitrix\UI\FileUploader\UploadRequest;

Loader::requireModule('ui');

/**
 * Uploads files into a file field of a process element with the same rights the element form checks on save.
 */
final class ElementFieldUploaderController extends UploaderController
{
	public const SCRIPT_EXTENSION_ERROR = 'LISTS_FILE_UPLOADER_SCRIPT_EXTENSION';

	private const PICTURE_FIELDS = ['PREVIEW_PICTURE', 'DETAIL_PICTURE'];

	private ?array $iBlock = null;
	private ?array $field = null;
	private bool $isFieldLoaded = false;

	public function __construct(array $options)
	{
		$elementId = self::toInt($options['elementId'] ?? null);
		// the section matters for a new element only: an existing one is edited by its own rights
		$sectionId = $elementId === 0 ? max(self::toInt($options['sectionId'] ?? null), 0) : 0;

		parent::__construct([
			'iBlockId' => self::toInt($options['iBlockId'] ?? null),
			'elementId' => $elementId,
			'sectionId' => $sectionId,
			'fieldId' => is_string($options['fieldId'] ?? null) ? $options['fieldId'] : '',
		]);
	}

	public function isAvailable(): bool
	{
		$iBlock = $this->getIBlock();
		if ($iBlock === null)
		{
			return false;
		}

		return
			FileFieldEditability::isTileContext((string)$iBlock['IBLOCK_TYPE_ID'], (int)$iBlock['SOCNET_GROUP_ID'])
			&& $this->getField() !== null;
	}

	public function getConfiguration(): Configuration
	{
		$configuration = new Configuration();
		$configuration->setMaxFileSize(Configuration::getPhpMaxUploadSize());

		$fieldId = $this->getFieldId();
		if (in_array($fieldId, self::PICTURE_FIELDS, true))
		{
			return $configuration->acceptOnlyImages();
		}

		$fileTypes = $this->getPropertyFileTypes();
		if (empty($fileTypes))
		{
			return $configuration;
		}

		$imageTypes = array_map('mb_strtolower', Configuration::getImageExtensions(false));
		if (empty(array_diff($fileTypes, $imageTypes)))
		{
			return $configuration->acceptOnlyImages();
		}

		return $configuration->setAcceptedFileTypes(
			array_map(static fn(string $type): string => '.' . $type, $fileTypes)
		);
	}

	public function canUpload(?UploadRequest $uploadRequest = null): bool|CanUploadResult
	{
		if (!$this->hasRights())
		{
			return false;
		}

		$fileName = $uploadRequest?->getName() ?? '';
		if ($fileName !== '' && !CurrentUser::get()->isAdmin() && HasScriptExtension($fileName))
		{
			$result = new CanUploadResult();
			$result->addError(new UploaderError(
				self::SCRIPT_EXTENSION_ERROR,
				(string)Loc::getMessage('LISTS_FILE_UPLOADER_SCRIPT_EXTENSION'),
			));

			return $result;
		}

		return true;
	}

	public function canView(): bool
	{
		return $this->hasRights();
	}

	public function verifyFileOwner(FileOwnershipCollection $files): void
	{
	}

	public function canRemove(): bool
	{
		return $this->hasRights();
	}

	private function hasRights(): bool
	{
		$userId = (int)CurrentUser::get()->getId();
		$elementId = $this->getElementId();
		if ($userId <= 0 || $elementId < 0 || !$this->isAvailable())
		{
			return false;
		}

		$iBlock = $this->getIBlock();
		$accessService = new AccessService(
			$userId,
			new Param([
				'IBLOCK_TYPE_ID' => (string)$iBlock['IBLOCK_TYPE_ID'],
				'IBLOCK_ID' => $this->getIBlockId(),
				'SOCNET_GROUP_ID' => (int)$iBlock['SOCNET_GROUP_ID'],
			])
		);

		if ($elementId === 0)
		{
			$canWrite = $this->canAddElement($accessService);
		}
		else
		{
			$canWrite = $this->canEditElement($accessService, $userId);
		}

		return $canWrite && FileFieldEditability::isEditableInForm($this->getField(), $elementId);
	}

	private function canAddElement(AccessService $accessService): bool
	{
		$sectionId = $this->getSectionId();
		if ($sectionId > 0)
		{
			$section = SectionTable::getRow([
				'select' => ['ID'],
				'filter' => [
					'=ID' => $sectionId,
					'=IBLOCK_ID' => $this->getIBlockId(),
				],
			]);
			if ($section === null)
			{
				return false;
			}
		}

		return $accessService->canUserAddElement($sectionId, $this->getIBlockId())->isSuccess();
	}

	private function canEditElement(AccessService $accessService, int $userId): bool
	{
		$elementId = $this->getElementId();
		$element = ElementTable::getRow([
			'select' => ['ID', 'CREATED_BY'],
			'filter' => [
				'=ID' => $elementId,
				'=IBLOCK_ID' => $this->getIBlockId(),
			],
		]);
		if ($element === null)
		{
			return false;
		}

		$response = $accessService->canUserEditElement($elementId, 0, $this->getIBlockId());
		if (!$response->isSuccess() || $response->getRightParam()?->getClosedStatusSocnetGroup())
		{
			return false;
		}

		if (
			\CLists::isEnabledLockFeature($this->getIBlockId())
			&& \CIBlockElement::WF_IsLocked($elementId, $lockedBy, $dateLock)
			&& (int)$lockedBy !== $userId
		)
		{
			return false;
		}

		return $this->canWriteDocument($userId, (int)$element['CREATED_BY']);
	}

	private function canWriteDocument(int $userId, int $createdBy): bool
	{
		$iBlock = $this->getIBlock();
		$iBlockTypeId = (string)$iBlock['IBLOCK_TYPE_ID'];
		if (
			!Loader::includeModule('bizproc')
			|| !\CLists::isBpFeatureEnabled($iBlockTypeId)
			|| ($iBlock['BIZPROC'] ?? null) === 'N'
		)
		{
			return true;
		}

		$documentType = \BizprocDocument::generateDocumentComplexType($iBlockTypeId, $this->getIBlockId());
		$documentId = \BizprocDocument::getDocumentComplexId($iBlockTypeId, $this->getElementId());

		$userGroups = CurrentUser::get()->getUserGroups();
		if ($createdBy === $userId)
		{
			$userGroups[] = 'author';
		}

		return (bool)\CBPDocument::canUserOperateDocument(
			\CBPCanUserOperateOperation::WriteDocument,
			$userId,
			$documentId,
			[
				'AllUserGroups' => $userGroups,
				'DocumentStates' => \CBPDocument::getDocumentStates($documentType, $documentId),
			]
		);
	}

	private function getIBlock(): ?array
	{
		if ($this->iBlock === null && $this->getIBlockId() > 0 && Loader::includeModule('iblock'))
		{
			$iBlock = \CIBlock::GetArrayByID($this->getIBlockId());
			$this->iBlock = is_array($iBlock) ? $iBlock : null;
		}

		return $this->iBlock;
	}

	private function getField(): ?array
	{
		if ($this->isFieldLoaded)
		{
			return $this->field;
		}
		$this->isFieldLoaded = true;

		$fieldId = $this->getFieldId();
		if (
			$this->getIBlock() === null
			|| (!in_array($fieldId, self::PICTURE_FIELDS, true) && !preg_match('/^PROPERTY_\d+$/', $fieldId))
			|| !\CListPermissions::CheckFieldId($this->getIBlockId(), $fieldId)
		)
		{
			return null;
		}

		$fields = (new \CList($this->getIBlockId()))->GetFields();
		$field = $fields[$fieldId] ?? null;
		if (is_array($field) && FileFieldEditability::isFileField($fieldId, $field))
		{
			$this->field = $field;
		}

		return $this->field;
	}

	/**
	 * @return string[] Lowercase extensions without a dot.
	 */
	private function getPropertyFileTypes(): array
	{
		if (!preg_match('/^PROPERTY_(\d+)$/', $this->getFieldId(), $match) || !Loader::includeModule('iblock'))
		{
			return [];
		}

		$property = \CIBlockProperty::GetPropertyArray((int)$match[1], $this->getIBlockId());
		if (!is_array($property) || ($property['PROPERTY_TYPE'] ?? null) !== 'F')
		{
			return [];
		}

		$fileTypes = [];
		foreach (explode(',', (string)($property['FILE_TYPE'] ?? '')) as $fileType)
		{
			$fileType = ltrim(mb_strtolower(trim($fileType)), '.');
			if ($fileType !== '')
			{
				$fileTypes[] = $fileType;
			}
		}

		return array_values(array_unique($fileTypes));
	}

	private function getIBlockId(): int
	{
		return $this->getOption('iBlockId', 0);
	}

	private function getElementId(): int
	{
		return $this->getOption('elementId', 0);
	}

	private function getSectionId(): int
	{
		return $this->getOption('sectionId', 0);
	}

	private function getFieldId(): string
	{
		return $this->getOption('fieldId', '');
	}

	private static function toInt(mixed $value): int
	{
		return is_numeric($value) ? (int)$value : 0;
	}
}
