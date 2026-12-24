<?php

use Bitrix\Disk\Configuration;
use Bitrix\Disk\Integration\Bitrix24Manager;
use Bitrix\Disk\Internal\Service\UnifiedLink\UnifiedLinkAccessService;
use Bitrix\Disk\Internal\Service\UnifiedLink\UnifiedLinkUrl;
use Bitrix\Disk\Internal\Service\SyncConflict\SyncConflictMark;
use Bitrix\Disk\Internals\DiskComponent;
use Bitrix\Disk\Internals\Engine\Contract\SidePanelWrappable;
use Bitrix\Disk\TypeFile;
use Bitrix\Disk\User;
use Bitrix\Disk\Ui\FileAttributes;
use Bitrix\Disk\Version;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Web\Uri;

if (!defined("B_PROLOG_INCLUDED") || B_PROLOG_INCLUDED !== true)
{
	die();
}

Loc::loadMessages(__FILE__);

class CDiskFileHistoryComponent extends DiskComponent implements SidePanelWrappable
{
	const ERROR_COULD_NOT_FIND_OBJECT  = 'DISK_FH_22001';
	const ERROR_COULD_NOT_FIND_VERSION = 'DISK_FH_22002';

	protected UnifiedLinkAccessService $unifiedLinkAccessService;
	protected UnifiedLinkUrl $unifiedLinkUrl;
	/** @var \Bitrix\Disk\File */
	protected $file;

	protected $componentId = 'file_history';
	protected bool $isViewByUnifiedLink = false;

	public function __construct($component = null)
	{
		parent::__construct($component);

		$serviceLocator = ServiceLocator::getInstance();
		$this->unifiedLinkAccessService = $serviceLocator->get(UnifiedLinkAccessService::class);
		$this->unifiedLinkUrl = $serviceLocator->get(UnifiedLinkUrl::class);
	}

	protected function processBeforeAction($actionName)
	{
		parent::processBeforeAction($actionName);

		if (!Bitrix24Manager::isFeatureEnabled('disk_file_history'))
		{
			return false;
		}

		$this->isViewByUnifiedLink = $this->isViewByUnifiedLink();
		$securityContext = $this->storage->getCurrentUserSecurityContext($this->isViewByUnifiedLink);
		if (!$this->file->canRead($securityContext))
		{
			$this->showAccessDenied();

			return false;
		}

		return true;
	}

	protected function prepareParams()
	{
		parent::prepareParams();

		if (!($this->arParams['FILE'] instanceof \Bitrix\Disk\File))
		{
			throw new \Bitrix\Main\ArgumentException('FILE is required');
		}
		$this->file = $this->arParams['FILE'];

		return $this;
	}

	protected function processActionDefault()
	{
		$this->application->setTitle(Loc::getMessage('DISK_FILE_VIEW_VERSION_PAGE_TITLE'));

		$gridId = 'file_version_list';

		$this->arResult = [
			'VERSION_GRID' => $this->getVersionGridData($gridId),
			'FILE' => [
				'ID' => $this->file->getId(),
				'UNIQUE_CODE' => $this->file->getUniqueCode(),
			],
			'IS_VIEW_BY_UNIFIED_LINK' => $this->isViewByUnifiedLink,
		];

		$this->includeComponentTemplate();
	}

	private function buildVersionFilter(): array
	{
		$dayLimit = Configuration::getFileVersionTtl();
		if ($dayLimit === -1 || $this->file->hasAttachedObjects())
		{
			return [];
		}

		return [
			'>CREATE_TIME' => DateTime::createFromTimestamp(time() - $dayLimit * 86400),
		];
	}

	private function getVersionGridData($gridId)
	{
		$grid = [
			'ID' => $gridId,
		];

		$gridOptions = new \Bitrix\Main\Grid\Options($grid['ID']);
		$gridSort = $gridOptions->getSorting(
			[
				'sort' => ['ID' => 'desc'],
				'vars' => ['by' => 'by', 'order' => 'order']
			]
		);

		$grid['SORT'] = $gridSort['sort'];
		$grid['SORT_VARS'] = $gridSort['vars'];

		$this->arResult['ITEMS'] = $this->file->getVersions(
			[
				'filter' => $this->buildVersionFilter(),
				'with' => ['CREATE_USER'],
				'order' => $gridSort['sort'],
			]
		);

		$securityContext = $this->storage->getCurrentUserSecurityContext($this->isViewByUnifiedLink);
		$canManageVersions = $this->file->canManageVersions($securityContext);
		$fileId = (int)$this->file->getId();
		$fileNameForJs = CUtil::JSEscape($this->file->getName());
		$urlManager = \Bitrix\Disk\Driver::getInstance()->getUrlManager();
		$rows = [];
		$syncConflictMarks = $this->collectSyncConflictMarks($this->arResult['ITEMS']);
		foreach ($this->arResult['ITEMS'] as $version)
		{
			$objectArray = $version->toArray();
			$actions = [];
			$canDownload = $this->file->canDownload($securityContext);
			$versionId = (int)$version->getId();
			$downloadUrl = $urlManager->getUrlForDownloadVersion($version);

			if ($this->isViewByUnifiedLink)
			{
				$versionUls = $this->unifiedLinkAccessService->getUlsForVersion(
					objectId: $version->getObjectId(),
					versionId: $version->getId(),
				);
				$downloadUrl = $this->unifiedLinkUrl->addUlsToUrl($downloadUrl, $versionUls);
			}
			if ($canDownload)
			{
				$actions[] = [
					"text" => Loc::getMessage('DISK_FILE_VIEW_HISTORY_ACT_DOWNLOAD'),
					"href" => $downloadUrl,
					'attrs' => [
						'data-testid' => 'disk-file-history-download-menu-item',
					],
				];
			}

			if ($canManageVersions)
			{
				if ((int)$this->file->getTypeFile() !== TypeFile::FLIPCHART)
				{
					$actions[] = [
						"text" => Loc::getMessage('DISK_FILE_VIEW_HISTORY_ACT_RESTORE'),
						"onclick" => "BX.Disk['FileHistoryComponent_{$this->getComponentId()}'].openRestoreConfirm({
							object: {
								id: {$fileId},
								name: '{$fileNameForJs}'
							},
							version: {
								id: {$versionId}
							}
						})",
					];
				}

				$actions[] = [
					"id" => "delete",
					"text" => Loc::getMessage('DISK_FILE_VIEW_HISTORY_ACT_DELETE'),
					"onclick" => "BX.Disk['FileHistoryComponent_{$this->getComponentId()}'].openDeleteConfirm({
						object: {
							id: {$fileId},
							name: '{$fileNameForJs}'
						},
						version: {
							id: {$versionId}
						}
					})",
				];
			}

			$fileFromVersion = $version->getObject();

			$sourceUrl = $canDownload
				? $downloadUrl
				: $urlManager->getUrlForShowVersionView($version)
			;

			if ($this->isViewByUnifiedLink && !$canDownload)
			{
				$sourceUrl = $this->unifiedLinkUrl->addUlsToUrl($sourceUrl, $versionUls);
			}

			$attr = FileAttributes::tryBuildByFileId(
				$version->getFileId(),
				new Uri($sourceUrl),
				$fileFromVersion,
				$version,
			)
				->setTitle($version->getName())
				->setGroupBy($this->componentId)
				->setVersionId($version->getId())
				->setDownloadDisabled(!$canDownload)
				->setMarkdownTabAllowed()
			;

			if ((int)$this->file->getTypeFile() === TypeFile::FLIPCHART)
			{
				$openUrl = $this->getUrlManager()->getUrlForViewBoardVersion($this->file, (int)$version->getId());
				$attr->addAction([
					'type' => 'open',
					'buttonIconClass' => ' ',
					'action' => 'BX.Disk.Viewer.Actions.openInNewTab',
					'params' => [
						'objectId' => $version->getFileId(),
						'url' => $openUrl,
					],
				]);
			}

			$createUser = $version->getCreateUser();
			$createdByLink = \CComponentEngine::makePathFromTemplate(
				$this->arParams['PATH_TO_USER'],
				['user_id' => $version->getCreatedBy()]
			);

			$anchorCreateUser = "
				<div class=\"bx-disk-user-link\">{$createUser->renderAvatar()}<a target='_blank' href=\"{$createdByLink}\" id=\"\">" . htmlspecialcharsbx(
					$createUser->getFormattedName()) . "</a></div>
			";

			$rows[] = [
				'data' => $objectArray,
				'columns' => [
					'FORMATTED_SIZE' => CFile::formatSize($version->getSize()),
					'NAME' => "<button type=\"button\" class=\"disk-file-history-version-name\" data-testid=\"disk-file-history-version-name\" {$attr}>" . htmlspecialcharsbx($version->getName()) . "</button>"
						. $this->renderSyncConflictBadges($version, $syncConflictMarks),
					'CREATE_USER' => $anchorCreateUser,
					'CREATE_TIME_VERSION' => $version->getCreateTime(),
					'CREATE_TIME_FILE' => $version->getObjectCreateTime(),
					'UPDATE_TIME_FILE' => $version->getObjectUpdateTime(),
				],
				'actions' => $actions,
			];
		}

		$grid['ROWS'] = $this->hideDeleteIfThereOnlyOneVersion($rows);
		$grid['TOTAL_ROWS_COUNT'] = count($rows);
		$grid['HEADERS'] = [
			[
				'id' => 'CREATE_USER',
				'name' => Loc::getMessage('DISK_FILE_VIEW_VERSION_COLUMN_CREATE_USER_2'),
				'default' => true,
			],
			[
				'id' => 'NAME',
				'name' => Loc::getMessage('DISK_FILE_VIEW_VERSION_COLUMN_NAME'),
				'default' => true,
			],
			[
				'id' => 'CREATE_TIME_VERSION',
				'name' => Loc::getMessage('DISK_FILE_VIEW_VERSION_COLUMN_CREATE_TIME_2'),
				'default' => true,
			],
			[
				'id' => 'FORMATTED_SIZE',
				'name' => Loc::getMessage('DISK_FILE_VIEW_VERSION_COLUMN_FORMATTED_SIZE'),
				'default' => true,
			],
			[
				'id' => 'ID',
				'name' => 'ID',
				'default' => false,
			],
		];

		return $grid;
	}

	/**
	 * @param Version[] $versions
	 * @return array{
	 *     marks: array<int, SyncConflictMark>,
	 *     versions: array<int, Version>,
	 *     overwrittenBy: array<int, Version>,
	 * }
	 */
	private function collectSyncConflictMarks(array $versions): array
	{
		$result = ['marks' => [], 'versions' => [], 'overwrittenBy' => []];
		foreach ($versions as $version)
		{
			$result['versions'][(int)$version->getId()] = $version;
			$mark = $version->getSyncConflictMark();
			if ($mark)
			{
				$result['marks'][(int)$version->getId()] = $mark;
				$result['overwrittenBy'][$mark->overwrittenVersionId] = $version;
			}
		}

		return $result;
	}

	/**
	 * The badges after the name of the version: the version a desktop save was written over and the version
	 * of that save. The titles carry the details, user values are escaped.
	 */
	private function renderSyncConflictBadges(Version $version, array $syncConflictMarks): string
	{
		$versionId = (int)$version->getId();
		$html = '';

		$mark = $syncConflictMarks['marks'][$versionId] ?? null;
		if ($mark)
		{
			$html .= $this->renderSyncConflictBadge(
				Loc::getMessage('DISK_FILE_HISTORY_SYNC_CONFLICT_BADGE'),
				$this->buildConflictTitle($mark, $syncConflictMarks['versions'][$mark->overwrittenVersionId] ?? null),
			);
		}

		$overwrittenBy = $syncConflictMarks['overwrittenBy'][$versionId] ?? null;
		if ($overwrittenBy)
		{
			$html .= $this->renderSyncConflictBadge(
				Loc::getMessage('DISK_FILE_HISTORY_SYNC_OVERWRITTEN_BADGE'),
				(string)Loc::getMessage('DISK_FILE_HISTORY_SYNC_OVERWRITTEN_TITLE', [
					'#USER#' => $this->getUserName((int)$overwrittenBy->getCreatedBy()),
				]),
			);
		}

		return $html;
	}

	private function renderSyncConflictBadge(?string $text, string $title): string
	{
		return ' <span class="disk-file-history-sync-conflict" data-testid="disk-file-history-sync-conflict" title="'
			. htmlspecialcharsbx($title) . '">' . htmlspecialcharsbx((string)$text) . '</span>';
	}

	private function buildConflictTitle(SyncConflictMark $mark, ?Version $overwritten): string
	{
		$user = $this->getUserName($mark->overwrittenById);
		$baseTime = $this->parseClientVersionTime($mark->clientVersion);
		$hasTime = $overwritten !== null;
		$hasBase = $baseTime !== null;
		$hasDevice = $mark->deviceName !== null && $mark->deviceName !== '';
		$replace = [
			'#USER#' => $user,
			'#TIME#' => $hasTime ? $this->formatTime($overwritten->getCreateTime()) : '',
			'#BASE_TIME#' => $hasBase ? $this->formatTime($baseTime) : '',
			'#DEVICE#' => (string)$mark->deviceName,
		];

		$code = match (true) {
			$hasTime && $hasBase && $hasDevice => 'TITLE_BASE_DEVICE',
			$hasTime && $hasBase => 'TITLE_BASE',
			$hasTime && $hasDevice => 'TITLE_DEVICE',
			$hasTime => 'TITLE',
			$hasBase && $hasDevice => 'TITLE_NO_TIME_BASE_DEVICE',
			$hasBase => 'TITLE_NO_TIME_BASE',
			$hasDevice => 'TITLE_NO_TIME_DEVICE',
			default => 'TITLE_NO_TIME',
		};
		$title = Loc::getMessage('DISK_FILE_HISTORY_SYNC_CONFLICT_' . $code, $replace);

		return (string)$title;
	}

	/**
	 * The desktop sends the version of a file as the milliseconds of its time, the way the legacy API
	 * formats it: seconds with a '000' tail.
	 */
	private function parseClientVersionTime(string $clientVersion): ?DateTime
	{
		if (!preg_match('/^\d{4,}000$/', $clientVersion))
		{
			return null;
		}

		return DateTime::createFromTimestamp((int)substr($clientVersion, 0, -3));
	}

	private function formatTime(?DateTime $time): string
	{
		if (!$time)
		{
			return '';
		}
		$userTime = clone $time;

		return (string)$userTime->toUserTime();
	}

	protected function getUserName(int $userId): string
	{
		$user = $userId > 0 ? User::loadById($userId) : null;

		return $user ? (string)$user->getFormattedName() : '';
	}

	private function hideDeleteIfThereOnlyOneVersion($versionRows)
	{
		if (count($versionRows) === 1)
		{
			foreach ($versionRows[0]['actions'] as $i => $action)
			{
				if (isset($action['id']) && $action['id'] === 'delete')
				{
					unset($versionRows[0]['actions'][$i]);
				}
			}
		}

		return $versionRows;
	}

	private function isViewByUnifiedLink(): bool
	{
		$uls = $this->unifiedLinkUrl->getUlsFromRequest($this->request);

		return
			is_string($uls)
			&& $this->unifiedLinkAccessService->validateUlsForObjectId($this->file->getId(), $uls)
		;
	}
}
