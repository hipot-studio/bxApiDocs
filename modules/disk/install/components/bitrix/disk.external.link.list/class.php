<?php

use Bitrix\Disk\BaseObject;
use Bitrix\Disk\Driver;
use Bitrix\Disk\ExternalLink;
use Bitrix\Disk\File;
use Bitrix\Disk\Internal\Service\ExternalLink\ExternalLinkAccessService;
use Bitrix\Disk\Internals\DiskComponent;
use Bitrix\Disk\Security\DiskSecurityContext;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Grid;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Type\Collection;

if(!defined("B_PROLOG_INCLUDED") || B_PROLOG_INCLUDED!==true)die();

Loc::loadMessages(__FILE__);

class CDiskExternalLinkListComponent extends DiskComponent
{
	protected $componentId = 'external_link_list';
	/** @var \Bitrix\Disk\Folder */
	protected $folder;
	/** @var  array */
	protected $breadcrumbs;

	private const DELETE_BATCH_SIZE = 100;

	private function processGridActions($gridId)
	{
		$buttonName = 'action_button_' . $gridId;
		if (!Bitrix\Main\Grid\Context::isInternalRequest() || !$this->existActionButton($buttonName) || !check_bitrix_sessid())
		{
			return;
		}

		if ($this->getActionButtonValue($buttonName) !== 'delete')
		{
			return;
		}

		$rowIds = array_unique(array_filter(array_map('intval', (array)$this->request->getPost('rows'))));
		foreach (array_chunk($rowIds, self::DELETE_BATCH_SIZE) as $chunk)
		{
			$this->deleteExternalLinks($chunk);
		}
	}

	/**
	 * Deletes the links by one portion: the links and the options of their files are loaded at once,
	 * so the check of the right does not query the database for every row.
	 *
	 * @param int[] $ids
	 * @return int The number of deleted links.
	 */
	protected function deleteExternalLinks(array $ids): int
	{
		if (empty($ids))
		{
			return 0;
		}

		/** @var ExternalLink[] $externalLinks */
		$externalLinks = ExternalLink::getModelList([
			'filter' => ['@ID' => $ids],
			'with' => ['OBJECT.STORAGE'],
		]);

		$files = [];
		foreach ($externalLinks as $externalLink)
		{
			$file = $externalLink->getFile();
			if ($file)
			{
				$files[] = $file;
			}
		}
		BaseObject::preloadObjectOptions($files);

		$deleted = 0;
		foreach ($externalLinks as $externalLink)
		{
			if ($this->deleteExternalLink($externalLink))
			{
				$deleted++;
			}
		}

		return $deleted;
	}

	protected function deleteExternalLink(ExternalLink $externalLink): bool
	{
		$file = $externalLink->getFile();
		if (!$file)
		{
			return false;
		}

		// the same right as the single disabling in ajax.php: reading alone does not let manage the link
		$externalLinkAccessService = ServiceLocator::getInstance()->get(ExternalLinkAccessService::class);
		if (!$externalLinkAccessService->canManageExternalLink($file))
		{
			return false;
		}

		return (bool)$externalLink->delete();
	}

	protected function existActionButton($buttonName)
	{
		return $this->getActionButtonValue($buttonName) !== null;
	}

	protected function getActionButtonValue($buttonName)
	{
		if (!$this->request->isPost())
		{
			return null;
		}

		$controls = $this->request->getPost('controls');
		if (empty($controls[$buttonName]))
		{
			return null;
		}

		return $controls[$buttonName];
	}

	protected function processActionDefault()
	{
		$gridId = $this->componentId;

		$this->application->setTitle(htmlspecialcharsbx($this->storage->getProxyType()->getTitleForCurrentUser()));

		$this->processGridActions($gridId);

		$proxyType = $this->storage->getProxyType();
		$this->arResult = [
			'GRID' => $this->getGridData($gridId),
			'ROOT_OBJECT' => [
				'NAME' => $proxyType->getTitleForCurrentUser(),
				'LINK' => $proxyType->getBaseUrlFolderList(),
				'ID' => $this->storage->getRootObjectId(),
			],
			'STORAGE' => [
				'ID' => $this->storage->getId(),
			],
		];

		$this->includeComponentTemplate();
	}

	private function getGridData($gridId)
	{
		$grid = [
			'ID' => $gridId,
		];

		$securityContext = $this->storage->getCurrentUserSecurityContext();
		$parameters = [
			'with' => ['FILE', 'CREATE_USER'],
			'filter' => [
				'IS_EXPIRED' => false,
				'OBJECT.STORAGE_ID' => $this->storage->getId(),
				'CREATED_BY' => $this->getUser()->getId(),
			],
		];
		$parameters = Driver::getInstance()->getRightsManager()->addRightsCheck($securityContext, $parameters, ['OBJECT_ID', 'OBJECT.CREATED_BY']);
		$items = ExternalLink::getModelList($parameters);

		Collection::sortByColumn($items, [
			'CREATE_TIME' => [SORT_NUMERIC, SORT_ASC],
		]);

		$urlManager = Driver::getInstance()->getUrlManager();
		$currentUrl = $this->request->getRequestUri();
		$rows = array();
		$files = [];

		foreach ($items as $externalLink)
		{
			$file = $externalLink->getFile();

			if (!$file)
			{
				continue;
			}

			$files[] = $file;
		}

		if ($securityContext instanceof DiskSecurityContext)
		{
			$securityContext->preloadOperationsForObjects($files);
		}

		foreach ($items as $externalLink)
		{
			/** @var ExternalLink $externalLink */
			$exportData = $externalLink->toArray();

			$file = $externalLink->getFile();
			if (!$file)
			{
				continue;
			}

			$nameSpecialChars = htmlspecialcharsbx($file->getName());
			$createDateText = htmlspecialcharsbx((string)$externalLink->getCreateTime());
			$openUrl = $urlManager->getUrlFocusController('openFileDetail', ['fileId' => $file->getId(), 'back' => $currentUrl]);

			$actions = [
				[
					'text' => Loc::getMessage('DISK_EXTERNAL_LINK_LIST_ACT_OPEN'),
					'href' => $openUrl,
				],
			];

			if ($file->canDownload($securityContext))
			{
				$actions[] = [
					'text' => Loc::getMessage('DISK_EXTERNAL_LINK_LIST_ACT_DOWNLOAD'),
					'href' => $urlManager->getUrlForDownloadFile($file),
					'attrs' => [
						'data-testid' => 'disk-external-link-list-download-menu-item',
					],
				];
			}

			$actions[] = [
				'text' => Loc::getMessage('DISK_EXTERNAL_LINK_LIST_ACT_GET_EXTERNAL_LINK'),
				'onclick' => "BX.Disk['ExternalLinkListClass_{$this->getComponentId()}'].showExternalLink({$externalLink->getId()}, {$externalLink->getObjectId()});",
			];

			$actions[] = [
				'text' => Loc::getMessage('DISK_EXTERNAL_LINK_LIST_ACT_DISABLE_EXTERNAL_LINK'),
				'onclick' => "BX.Disk['ExternalLinkListClass_{$this->getComponentId()}'].disableExternalLink({$externalLink->getId()}, {$externalLink->getObjectId()});",
			];

			$columnName = "
				<table class=\"bx-disk-object-name\"><tr>
						<td style=\"width: 45px;\"><div data-object-id=\"{$externalLink->getId()}\" class=\"draggable bx-file-icon-container-small bx-disk-file-icon\"></div></td>
						<td><a class=\"bx-disk-folder-title\" id=\"disk_obj_{$externalLink->getId()}\" href=\"{$openUrl}\" data-bx-dateModify=\"{$createDateText}\">{$nameSpecialChars}</a></td>
				</tr></table>
			";

			$createdByLink = \CComponentEngine::makePathFromTemplate($this->arParams['PATH_TO_USER'], ["user_id" => $externalLink->getCreatedBy()]);
			$rows[] = [
				'data' => $exportData,
				'columns' => [
					'CREATE_TIME' => formatDate('x', $externalLink->getCreateTime()->getTimestamp(), (time() + CTimeZone::getOffset())),
					'UPDATE_TIME' => formatDate('x', $externalLink->getCreateTime()->getTimestamp(), (time() + CTimeZone::getOffset())),
					'NAME' => $columnName,
					'FORMATTED_SIZE' => CFile::formatSize($file->getSize()),
					'DOWNLOAD_COUNT' => $externalLink->getDownloadCount() ?: 0,
					'CREATE_USER' => "
						<div class=\"bx-disk-user-link\"><a target='_blank' href=\"{$createdByLink}\" id=\"\">" . htmlspecialcharsbx($externalLink->getCreateUser()->getFormattedName()) . "</a></div>
					",
				],
				'actions' => $actions,
			];
		}
		unset($externalLink);

		$grid['MODE'] = 'list';
		$grid['HEADERS'] = $this->getGridHeaders();
		$grid['ROWS'] = $rows;
		$grid['TOTAL_ROWS_COUNT'] = count($rows);
		$grid['FOOTER'] = [];
		$grid['ACTION_PANEL'] = $this->getGroupActions($gridId);

		return $grid;
	}

	protected function getGroupActions($gridId)
	{
		$prefix = $gridId;

		$chooseAction = ['NAME' => Loc::getMessage('DISK_EXTERNAL_LINK_LIST_DEFAULT_ACTION'), 'VALUE' => 'none'];
		$disableLink = [
			'NAME' => Loc::getMessage('DISK_EXTERNAL_LINK_LIST_ACT_DISABLE_EXTERNAL_LINK_SHORT'),
			'CLASS' => 'icon remove',
			'VALUE' => 'delete',
			'ONCHANGE' => [
				[
					'ACTION' => Grid\Panel\Actions::CALLBACK,
					'CONFIRM' => true,
					'CONFIRM_APPLY_BUTTON' => Loc::getMessage(
						'DISK_EXTERNAL_LINK_LIST_ACT_DISABLE_EXTERNAL_LINK_SHORT',
					),
					'DATA' => [
						[
							'JS' => 'Grid.sendSelected()',
						],
					],
				],
			],
		];

		$dropDownList = [
			$chooseAction,
			$disableLink,
		];

		return [
			'GROUPS' => [
				[
					'ITEMS' => [
						[
							"TYPE" => Grid\Panel\Types::DROPDOWN,
							"ID" => "action_button_{$prefix}",
							"NAME" => "action_button_{$prefix}",
							"ITEMS" => $dropDownList,
						],
					],
				],
			],
		];
	}

	/**
	 * @return array
	 */
	protected function getGridHeaders()
	{
		return [
			[
				'id' => 'ID',
				'name' => 'ID',
				'default' => false,
				'show_checkbox' => true,
			],
			[
				'id' => 'NAME',
				'name' => Loc::getMessage('DISK_EXTERNAL_LINK_LIST_COLUMN_NAME'),
				'default' => true,
			],
			[
				'id' => 'CREATE_TIME',
				'name' => Loc::getMessage('DISK_EXTERNAL_LINK_LIST_COLUMN_CREATE_TIME'),
				'default' => true,
			],
			[
				'id' => 'CREATE_USER',
				'name' => Loc::getMessage('DISK_EXTERNAL_LINK_LIST_COLUMN_CREATE_USER'),
				'default' => false,
			],
			[
				'id' => 'FORMATTED_SIZE',
				'name' => Loc::getMessage('DISK_EXTERNAL_LINK_LIST_COLUMN_FORMATTED_SIZE'),
				'default' => true,
			],
			[
				'id' => 'DOWNLOAD_COUNT',
				'name' => Loc::getMessage('DISK_EXTERNAL_LINK_LIST_COLUMN_DOWNLOAD_COUNT'),
				'default' => true,
			],
		];
	}
}
