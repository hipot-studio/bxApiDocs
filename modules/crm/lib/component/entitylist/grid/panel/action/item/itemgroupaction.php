<?php

namespace Bitrix\Crm\Component\EntityList\Grid\Panel\Action\Item;

use Bitrix\Crm\CallList\CallList;
use Bitrix\Crm\Category\Entity\Category;
use Bitrix\Crm\Component\EntityList\Grid\Panel\Action\CallList\Group\CreateCallListChildAction;
use Bitrix\Crm\Component\EntityList\Grid\Panel\Action\Item\Group\AssignChildAction;
use Bitrix\Crm\Component\EntityList\Grid\Panel\Action\Item\Group\ConvertChildAction;
use Bitrix\Crm\Component\EntityList\Grid\Panel\Action\Item\Group\CreateTaskChildAction;
use Bitrix\Crm\Component\EntityList\Grid\Panel\Action\Item\Group\DeleteChildAction;
use Bitrix\Crm\Component\EntityList\Grid\Panel\Action\Item\Group\ExcludeChildAction;
use Bitrix\Crm\Component\EntityList\Grid\Panel\Action\Item\Group\FindDuplicatesChildAction;
use Bitrix\Crm\Component\EntityList\Grid\Panel\Action\Item\Group\MergeChildAction;
use Bitrix\Crm\Component\EntityList\Grid\Panel\Action\Item\Group\ObserversChildAction;
use Bitrix\Crm\Component\EntityList\Grid\Panel\Action\Item\Group\RefreshAccountingDataChildAction;
use Bitrix\Crm\Component\EntityList\Grid\Panel\Action\Item\Group\RestartAutomationChildAction;
use Bitrix\Crm\Component\EntityList\Grid\Panel\Action\Item\Group\SetCategoryChildAction;
use Bitrix\Crm\Component\EntityList\Grid\Panel\Action\Item\Group\SetExportChildAction;
use Bitrix\Crm\Component\EntityList\Grid\Panel\Action\Item\Group\SetOpenedChildAction;
use Bitrix\Crm\Component\EntityList\Grid\Panel\Action\Item\Group\SetStageChildAction;
use Bitrix\Crm\Component\EntityList\Grid\Panel\Action\Item\Group\WhatsAppMessageChildAction;
use Bitrix\Crm\Component\EntityList\Grid\Panel\Action\Sender\Group\AddItemsToSegmentChildAction;
use Bitrix\Crm\Component\EntityList\Grid\Panel\Action\Sender\Group\AddLetterChildAction;
use Bitrix\Crm\Exclusion;
use Bitrix\Crm\Merger\EntityMergerFactory;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\UserField\UserFieldManager;
use Bitrix\Crm\V2\Internal\Access\Duplicate\DuplicateSearchAccess;
use Bitrix\Main\InvalidOperationException;
use Bitrix\Main\ModuleManager;

final class ItemGroupAction extends BaseItemGroupAction
{
	protected function prepareChildItems(): array
	{
		$clientTab = $this->gridSettings->getClientTab();
		if ($clientTab === null)
		{
			return $this->getStandardActions();
		}

		// all rows of the tab are hidden: nothing but unbinding (a button of the panel) and deletion can be applied
		$actions = $clientTab->canReadChildType === false ? [] : $this->getStandardActions();

		// the separate button of the tab panel is "Unbind", deletion goes to the dropdown with the same rights
		if ($this->canDeleteItemsInCategory())
		{
			$actions[] = new DeleteChildAction($this->factory->getEntityTypeId(), $this->getGridId());
		}

		return $actions;
	}

	private function getStandardActions(): array
	{
		$actions = [];

		if ($this->canUpdateItemsInCategory())
		{
			$actions = array_merge($actions, $this->getActionsForUserWithUpdateAccess());
		}
		else
		{
			$setCategoryAction = $this->getSetCategoryAction();
			if ($setCategoryAction !== null)
			{
				$actions[] = $setCategoryAction;
			}

			$whatsAppMessageAction = $this->getWhatsAppMessageAction();
			if ($whatsAppMessageAction !== null)
			{
				$actions[] = $whatsAppMessageAction;
			}
		}

		if (
			Exclusion\Manager::isEntityTypeSupported($this->factory->getEntityTypeId())
			&& Exclusion\Manager::checkCreatePermission()
		)
		{
			$actions[] = new ExcludeChildAction($this->factory->getEntityTypeId(), $this->getGridId());
		}

		if ($this->isDuplicateSearchAvailable())
		{
			$actions[] = new FindDuplicatesChildAction($this->factory->getEntityTypeId(), $this->getGridId());
		}

		return $actions;
	}

	private function isDuplicateSearchAvailable(?DuplicateSearchAccess $access = null): bool
	{
		$entityTypeId = $this->factory->getEntityTypeId();

		if (\CCrmOwnerType::IsClient($entityTypeId))
		{
			return false;
		}

		return ($access ?? new DuplicateSearchAccess())->isAvailable($entityTypeId, $this->userPermissions->getUserId());
	}

	private function getActionsForUserWithUpdateAccess(): array
	{
		$actions = [];
		$gridId = $this->getGridId();

		if (\Bitrix\Crm\Integration\Sender\GridPanel::isEntityTypeSupported($this->factory->getEntityTypeId()))
		{
			if (\Bitrix\Crm\Integration\Sender\GridPanel::canCurrentUserAddLetters())
			{
				$actions[] = new AddLetterChildAction($this->factory->getEntityTypeId(), $gridId);
			}
			if (\Bitrix\Crm\Integration\Sender\GridPanel::canCurrentUserModifySegments())
			{
				$actions[] = new AddItemsToSegmentChildAction($this->factory->getEntityTypeId(), $gridId);
			}
		}

		if (
			ModuleManager::isModuleInstalled('tasks')
			&& $this->factory->isUseInUserfieldEnabled()
			&& UserFieldManager::isEnabledInTasksUserField($this->factory->getEntityName())
		)
		{
			$actions[] = new CreateTaskChildAction($this->factory->getEntityTypeId(), $gridId);
		}

		if (!$this->gridSettings->isAllItemsCategory())
		{
			if ($this->factory->isStagesEnabled())
			{
				$actions[] = new SetStageChildAction($this->factory, $gridId, $this->gridSettings->getCategoryId());
			}

			$setCategoryAction = $this->getSetCategoryAction();
			if ($setCategoryAction !== null)
			{
				$actions[] = $setCategoryAction;
			}
		}

		$actions[] = new AssignChildAction($this->factory->getEntityTypeId(), $gridId);

		if (
			ObserversChildAction::isEntityTypeSupported($this->factory)
			&& ObserversChildAction::isChangeObserverPermitted($this->factory->getEntityTypeId(), $this->userPermissions, $this->gridSettings->getCategoryId())
		)
		{
			$actions[] = new ObserversChildAction($this->factory->getEntityTypeId(), $gridId);
		}

		if (
			ConvertChildAction::isEntityTypeSupported($this->factory->getEntityTypeId())
			&& ConvertChildAction::isConversionPermitted($this->factory->getEntityTypeId(), $this->userPermissions)
		)
		{
			$actions[] = new ConvertChildAction($this->factory->getEntityTypeId(), $this->userPermissions, $gridId);
		}

		if (RefreshAccountingDataChildAction::isEntityTypeSupported($this->factory->getEntityTypeId()))
		{
			$actions[] = new RefreshAccountingDataChildAction($this->factory->getEntityTypeId(), $gridId);
		}

		if (
			$this->canDeleteItemsInCategory() // if the user has both update and delete permissions
			&& EntityMergerFactory::isEntityTypeSupported($this->factory->getEntityTypeId())
		)
		{
			$entityTypeId = $this->factory->getEntityTypeId();
			$mergerUrl = Container::getInstance()->getRouter()->getEntityMergeUrl($entityTypeId);

			$actions[] = new MergeChildAction($entityTypeId, $gridId, $mergerUrl);
		}

		if (
			ModuleManager::isModuleInstalled('voximplant')
			&& CallList::isEntityTypeSupported($this->factory->getEntityTypeId())
		)
		{
			$actions[] = new CreateCallListChildAction($this->factory->getEntityTypeId(), $gridId);
		}

		$whatsAppMessageAction = $this->getWhatsAppMessageAction();
		if ($whatsAppMessageAction !== null)
		{
			$actions[] = $whatsAppMessageAction;
		}

		$actions[] = new SetOpenedChildAction($this->factory->getEntityTypeId(), $gridId);

		if (SetExportChildAction::isEntityTypeSupported($this->factory->getEntityTypeId()))
		{
			$actions[] = new SetExportChildAction($this->factory->getEntityTypeId(), $gridId);
		}

		if ($this->factory->isAutomationEnabled() && \Bitrix\Crm\Automation\Factory::isAutomationRunnable($this->factory->getEntityTypeId()))
		{
			$actions[] = new RestartAutomationChildAction($this->factory->getEntityTypeId(), $gridId);
		}

		return $actions;
	}

	private function getWhatsAppMessageAction(): ?WhatsAppMessageChildAction
	{
		$entityTypeId = $this->factory->getEntityTypeId();
		if (!WhatsAppMessageChildAction::isAvailable($entityTypeId, $this->gridSettings))
		{
			return null;
		}

		return new WhatsAppMessageChildAction(
			$entityTypeId,
			$this->gridSettings->getCategoryId(),
			$this->getGridId(),
		);
	}

	private function getSetCategoryAction(): ?SetCategoryChildAction
	{
		if (
			$this->gridSettings->isAllItemsCategory()
			|| !$this->factory->isCategoriesEnabled()
			|| $this->isInSystemCategory() // don't show on sign contr-agents and catalog suppliers
		)
		{
			return null;
		}

		return new SetCategoryChildAction(
			$this->factory,
			$this->getGridId(),
			$this->gridSettings->getCategoryId(),
		);
	}

	private function isInSystemCategory(): bool
	{
		$category = $this->getCategory();

		return $category && $category->getIsSystem();
	}

	private function getCategory(): ?Category
	{
		if (!$this->factory->isCategoriesEnabled())
		{
			throw new InvalidOperationException();
		}

		if ($this->gridSettings->isAllItemsCategory() || $this->gridSettings->getCategoryId() === null)
		{
			return null;
		}

		return $this->factory->getCategory($this->gridSettings->getCategoryId());
	}
}
