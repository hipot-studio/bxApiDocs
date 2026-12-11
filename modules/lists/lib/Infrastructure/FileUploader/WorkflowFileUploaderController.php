<?php

declare(strict_types=1);

namespace Bitrix\Lists\Infrastructure\FileUploader;

use Bitrix\Bizproc\FieldType;
use Bitrix\Lists\Api\Service\ServiceFactory\AccessService;
use Bitrix\Lists\Api\Service\WorkflowService;
use Bitrix\Lists\Internal\Integration\UI\FileUploader\FileFieldEditability;
use Bitrix\Lists\Service\Param;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Loader;
use Bitrix\UI\FileUploader\CanUploadResult;
use Bitrix\UI\FileUploader\CommitOptions;
use Bitrix\UI\FileUploader\Configuration;
use Bitrix\UI\FileUploader\FileOwnershipCollection;
use Bitrix\UI\FileUploader\UploaderController;
use Bitrix\UI\FileUploader\UploadRequest;

Loader::requireModule('ui');

/**
 * Uploads files of workflow parameters and constants in the process start form.
 *
 * A parameter file needs the rights to start the process, a constant file needs the rights to edit the process.
 * Committed files are stored like the files of the workflow start form (module bizproc, bizproc_wf directory).
 */
final class WorkflowFileUploaderController extends UploaderController
{
	public const KIND_PARAMETER = 'parameter';
	public const KIND_CONSTANT = 'constant';

	private const MODULE_ID = 'bizproc';
	private const SAVE_PATH = 'bizproc_wf';

	private ?array $iBlock = null;

	public function __construct(array $options)
	{
		$kind = $options['kind'] ?? null;

		parent::__construct([
			'iBlockId' => self::toInt($options['iBlockId'] ?? null),
			'templateId' => self::toInt($options['templateId'] ?? null),
			'fieldId' => is_string($options['fieldId'] ?? null) ? $options['fieldId'] : '',
			'kind' => in_array($kind, [self::KIND_PARAMETER, self::KIND_CONSTANT], true) ? $kind : '',
		]);
	}

	public function isAvailable(): bool
	{
		$iBlock = $this->getIBlock();

		return
			$iBlock !== null
			&& FileFieldEditability::isTileContext((string)$iBlock['IBLOCK_TYPE_ID'], (int)$iBlock['SOCNET_GROUP_ID']);
	}

	public function getConfiguration(): Configuration
	{
		$configuration = new Configuration();
		$configuration->setMaxFileSize(Configuration::getPhpMaxUploadSize());

		return $configuration;
	}

	public function getCommitOptions(): CommitOptions
	{
		return new CommitOptions([
			'moduleId' => self::MODULE_ID,
			'savePath' => self::SAVE_PATH,
		]);
	}

	public function canUpload(?UploadRequest $uploadRequest = null): CanUploadResult|bool
	{
		return $this->hasRights();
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
		if (
			$userId <= 0
			|| $this->getTemplateId() <= 0
			|| $this->getFieldId() === ''
			|| !$this->isAvailable()
			|| !Loader::includeModule('bizproc')
		)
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
		$workflowService = new WorkflowService($iBlock);

		return match ($this->getKind())
		{
			self::KIND_PARAMETER => $this->canUploadParameter($accessService, $workflowService, $userId),
			self::KIND_CONSTANT => $this->canUploadConstant($accessService, $workflowService),
			default => false,
		};
	}

	private function canUploadParameter(
		AccessService $accessService,
		WorkflowService $workflowService,
		int $userId,
	): bool
	{
		if (!$accessService->canUserAddElement(0, $this->getIBlockId())->isSuccess())
		{
			return false;
		}

		$userGroups = CurrentUser::get()->getUserGroups();
		// The starter becomes the author of the new element.
		$userGroups[] = 'author';
		if (!$workflowService->canUserWriteDocument(0, $userId, $userGroups))
		{
			return false;
		}

		$startupStates = $workflowService->getDocumentStates($workflowService->getComplexDocumentId(0));

		return $this->hasFileProperty($startupStates, 'TEMPLATE_PARAMETERS');
	}

	private function canUploadConstant(AccessService $accessService, WorkflowService $workflowService): bool
	{
		if (!$accessService->canUserEditIBlock($this->getIBlockId())->isSuccess())
		{
			return false;
		}

		return $this->hasFileProperty($workflowService->getDocumentTypeStates(), 'TEMPLATE_CONSTANTS');
	}

	private function hasFileProperty(array $states, string $propertiesKey): bool
	{
		foreach ($states as $state)
		{
			if ((int)($state['TEMPLATE_ID'] ?? 0) !== $this->getTemplateId())
			{
				continue;
			}

			$properties = is_array($state[$propertiesKey] ?? null) ? $state[$propertiesKey] : [];
			$property = $properties[$this->getFieldId()] ?? null;

			return is_array($property) && ($property['Type'] ?? null) === FieldType::FILE;
		}

		return false;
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

	private function getIBlockId(): int
	{
		return $this->getOption('iBlockId', 0);
	}

	private function getTemplateId(): int
	{
		return $this->getOption('templateId', 0);
	}

	private function getFieldId(): string
	{
		return $this->getOption('fieldId', '');
	}

	private function getKind(): string
	{
		return $this->getOption('kind', '');
	}

	private static function toInt(mixed $value): int
	{
		return is_numeric($value) ? (int)$value : 0;
	}
}
