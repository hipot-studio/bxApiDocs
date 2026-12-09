<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Integration\UI\EntitySelector;

use Bitrix\Bizproc\Public\Event\Document\OnGetDocumentTypeEvent\DocumentTypeEventOptions;
use Bitrix\Bizproc\Public\Event\Document\OnGetDocumentTypeEvent\OnGetDocumentTypeEvent;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\EventResult;
use Bitrix\Main\Localization\Loc;
use Bitrix\UI\EntitySelector\BaseProvider;
use Bitrix\UI\EntitySelector\Dialog;
use Bitrix\UI\EntitySelector\Item;
use Bitrix\UI\EntitySelector\Tab;

class DocumentTypeProvider extends BaseProvider
{
	protected const TAB_ID = 'bizproc-document-type-tab';
	protected const ENTITY_ID = 'bizproc-document-type';
	//remove dependency check after DocumentTypeProvider::getPreselectedItems is implemented
	public const PRESELECTED_ITEMS_SUPPORTED = true;

	public function __construct(array $options = [])
	{
		parent::__construct();

		$this->setModuleIdsToOptions($options);
		$this->setModuleFiltersToOptions($options);
		$this->options['templateId'] = (int)($options['templateId'] ?? 0);
	}

	protected function setModuleIdsToOptions(array $options): void
	{
		$this->options['moduleIds'] = is_array($options['moduleIds'] ?? null) ? $options['moduleIds'] : [];
	}

	protected function getModuleIds(): array
	{
		return $this->getOptions()['moduleIds'] ?? [];
	}

	protected function getTemplateId(): int
	{
		return (int)($this->getOptions()['templateId'] ?? 0);
	}

	protected function setModuleFiltersToOptions(array $options): void
	{
		foreach ($this->getModuleIds() as $moduleId)
		{
			if (isset($options[$moduleId]) && is_array($options[$moduleId]))
			{
				$this->options[$moduleId] = $options[$moduleId];
			}
		}
	}

	private function getModuleOptions(): array
	{
		$options = [];
		foreach ($this->getModuleIds() as $moduleId)
		{
			if (isset($this->getOptions()[$moduleId]))
			{
				$options[$moduleId] = $this->getOptions()[$moduleId];
			}
		}

		return $options;
	}

	public function isAvailable(): bool
	{
		return $this->getCurrentUserId() > 0;
	}

	public function fillDialog(Dialog $dialog): void
	{
		$userId = $this->getCurrentUserId();

		$this->addTab($dialog);

		$modules = [];
		foreach ($this->loadDocumentTypes() as $documentType)
		{
			$moduleId = $documentType[0];
			if ($this->canUserOperateDocumentType($userId, $documentType))
			{
				$modules[$moduleId][] = $documentType;
			}
		}

		if (count($modules) === 1)
		{
			$singleSectionItem = null;
			foreach (reset($modules) as $documentType)
			{
				$documentItem = $this->getDocumentItem($dialog, $documentType);

				$sectionItem = $this->getSectionItem($dialog, $documentType);
				if ($sectionItem)
				{
					$sectionItem->addChild($documentItem);
					$dialog->addItem($sectionItem);
					$singleSectionItem = $sectionItem;

					continue;
				}

				$dialog->addItem($documentItem);
			}

			$items = $dialog->getItemCollection();
			if ($items->count() === 1 && $singleSectionItem)
			{
				$singleSectionItem->setNodeOptions(['open' => true]);
			}
		}
		else
		{
			foreach ($modules as $moduleId => $moduleDocumentTypes)
			{
				$moduleItem = $this->getModuleItem($dialog, $moduleId);
				$sectionMap = [];
				foreach ($moduleDocumentTypes as $documentType)
				{
					$documentItem = $this->getDocumentItem($dialog, $documentType);

					$sectionItem = $this->getSectionItem($dialog, $documentType);
					if ($sectionItem)
					{
						$sectionId = $sectionItem->getId();
						if (!isset($sectionMap[$sectionId]))
						{
							$sectionMap[$sectionId] = $sectionItem;
						}

						$sectionMap[$sectionId]->addChild($documentItem);

						continue;
					}

					$moduleItem->addChild($documentItem);
				}

				foreach ($sectionMap as $sectionItem)
				{
					$moduleItem->addChild($sectionItem);
				}

				$dialog->addItem($moduleItem);
			}
		}
	}

	protected function addTab(Dialog $dialog): void
	{
		$dialog->addTab(new Tab([
			'id' => static::TAB_ID,
			'title' => Loc::getMessage('BIZPROC_ENTITY_SELECTOR_DOCUMENT_TYPES_TAB_TITLE') ?? '',
			'itemOrder' => ['sort' => 'asc nulls last'],
			'stub' => true,
		]));
	}

	protected function getModuleItem(Dialog $dialog, string $moduleId): Item
	{
		$id = 'module:' . $moduleId;
		$moduleItem = $dialog->getItemCollection()->get(static::ENTITY_ID, $id);
		if ($moduleItem === null)
		{
			$moduleItem = new Item([
				'id' => $id,
				'entityId' => static::ENTITY_ID,
				'title' => \CBPHelper::getModuleName($moduleId) ?: $moduleId,
				'tabs' => static::TAB_ID,
				'customData' => ['moduleId' => $moduleId],
				'searchable' => false,
			]);
		}

		return $moduleItem;
	}

	protected function getSectionItem(Dialog $dialog, array $documentType): ?Item
	{
		[$moduleId, $entity, $docType] = $documentType;

		$documentService = \CBPRuntime::getRuntime()->getDocumentService();
		$sectionName = $documentService->getSectionName($documentType);

		if ($sectionName)
		{
			$sectionId = 'module:' . $moduleId . '@section:' . md5($sectionName);
			$sectionItem = $dialog->getItemCollection()->get(static::ENTITY_ID, $sectionId);
			if ($sectionItem === null)
			{
				$sectionItem = new Item([
					'id' => $sectionId,
					'entityId' => static::ENTITY_ID,
					'title' => $sectionName,
					'tabs' => static::TAB_ID,
					'searchable' => false,
				]);
			}

			return $sectionItem;
		}

		return null;
	}


	protected function getDocumentItem(Dialog $dialog, array $documentType): Item
	{
		[$moduleId, $entity, $docType] = $documentType;
		$id = implode('@', $documentType);
		$documentItem = $dialog->getItemCollection()->get(static::ENTITY_ID, $id);
		if ($documentItem === null)
		{
			$documentService = \CBPRuntime::getRuntime()->getDocumentService();

			$documentItem = new Item([
				'id' => $id,
				'entityId' => static::ENTITY_ID,
				'title' => $documentService->getDocumentTypeCaption($documentType),
				'supertitle' => $documentService->getEntityName($moduleId, $entity),
				'tabs' => static::TAB_ID,
				'customData' => [
					'moduleId' => $moduleId,
					'entity' => $entity,
					'documentType' => $docType,
				],
			]);
		}

		return $documentItem;
	}

	private function loadDocumentTypes(): array
	{
		$event = new OnGetDocumentTypeEvent(
			new DocumentTypeEventOptions(
				moduleIds: $this->getOptions()['moduleIds'],
				moduleOptions: $this->getModuleOptions(),
			)
		);
		$event->send();

		$types = [];
		foreach ($event->getResults() as $eventResult)
		{
			if ($eventResult->getType() !== EventResult::SUCCESS)
			{
				continue;
			}

			$parameters = $eventResult->getParameters();
			if (!isset($parameters['documentTypes']) || !is_array($parameters['documentTypes']))
			{
				continue;
			}

			foreach ($parameters['documentTypes'] as $documentType)
			{
				$normalizedDocumentType = \CBPHelper::normalizeComplexDocumentId($documentType);
				if ($normalizedDocumentType)
				{
					$types[] = $normalizedDocumentType;
				}
			}
		}

		return $types;
	}

	public function getItems(array $ids): array
	{
		return [];
	}

	protected function getCurrentUserId(): int
	{
		return (int)(CurrentUser::get()->getId());
	}

	protected function canUserOperateDocumentType(int $userId, array $documentType): bool
	{
		if ($this->isUserWorkflowTemplateAdmin($userId))
		{
			return true;
		}

		try
		{
			return \CBPDocument::canUserOperateDocumentType(
				\CBPCanUserOperateOperation::CreateWorkflow,
				$userId,
				$documentType,
				['WorkflowTemplateId' => $this->getTemplateId()],
			);
		}
		catch (\CBPArgumentNullException $exception)
		{}

		return false;
	}

	protected function isUserWorkflowTemplateAdmin(int $userId): bool
	{
		return (new \CBPWorkflowTemplateUser($userId))->isAdmin();
	}

	public function getPreselectedItems(array $ids): array
	{
		$items = [];
		$userId = $this->getCurrentUserId();

		foreach ($ids as $id)
		{
			$documentType = explode('@', $id);

			if (!$this->canUserOperateDocumentType($userId, $documentType))
			{
				continue;
			}

			$dialog = new Dialog([]);
			$item = $this->getDocumentItem($dialog, $documentType);
			$items[] = $item;
		}

		return $items;
	}
}
