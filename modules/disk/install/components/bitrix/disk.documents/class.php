<?php

use Bitrix\Disk;
use Bitrix\Disk\Internals\BaseComponent;
use Bitrix\Disk\Driver;
use Bitrix\Disk\Internal\Service\Document\OfficeEditorAvailability;
use Bitrix\Disk\Internal\Service\ExternalLink\ExternalLinkLiveness;
use Bitrix\Disk\Public\Features\PasswordProtectedBadgeFlag;
use Bitrix\Disk\Type\DocumentGridVariant;
use Bitrix\Disk\TypeFile;
use Bitrix\Disk\Internals\Error\Error;
use Bitrix\Disk\Ui\FileAttributes;
use Bitrix\Main;
use Bitrix\Main\Analytics\AnalyticsEvent;
use Bitrix\Main\Engine\Contract\Controllerable;
use Bitrix\Main\UI\UiTour;

if(!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED!==true)die();

Main\Loader::requireModule('disk');

class CDiskDocumentsComponent extends BaseComponent implements Controllerable
{
	public const ERROR_COULD_NOT_VIEW_DOCUMENTS = 'DISK_DOCUMENTS_22000';

	private const FILTER_FILE_TYPE_FIELD_ID = 'FILE_TYPE_FILTERS';
	private const FILTER_WITH_EXTERNAL_LINK = 1;
	private const FILTER_SHARED_FROM_ME = 2;
	private const FILTER_SHARED_TO_ME = 3;
	/** Runtime fields of the list query the access fields of the filter are checked by, see getAccessFilterFields(). */
	private const SHARED_FROM_ME_FIELD = 'DOCUMENTS_FILTER_SHARED_FROM_ME';
	private const SHARED_TO_ME_FIELD = 'DOCUMENTS_FILTER_SHARED_TO_ME';
	private const WITH_EXTERNAL_LINK_FIELD = 'DOCUMENTS_FILTER_WITH_EXTERNAL_LINK';
	/** The runtime field of the list query the categories are checked by, see buildFileTypeField(). */
	private const FILE_TYPE_FIELD = 'DOCUMENTS_FILTER_FILE_TYPE';

	/** /disk/all/ keeps the id the sections shared before they got filters of their own */
	private const LEGACY_FILTER_ID = 'diskDocumentsFilter';
	private const DOCUMENTS_FILTER_ID = 'diskDocumentsListFilter';
	private const BOARDS_FILTER_ID = 'diskBoardsFilter';
	private const LEGACY_FILE_TYPE_FIELD_ID = 'TYPE_FILE';
	private const FILTER_OPTIONS_CATEGORY = 'main.ui.filter';
	private const COMMON_FILTER_OPTIONS_CATEGORY = 'main.ui.filter.common';
	/** The filters whose saved default filter got the fields of the presets: a migration marker, not a feature flag. */
	private const FILTER_FIELDS_MARKER_NAME = 'documents_filter_fields_v1';

	/** Preset ids are a part of saved user filter settings, so they are never renamed after the release. */
	private const FILE_TYPE_BY_PRESET_ID = [
		'disk_documents_type_document' => Disk\FilePicker\Filter::TYPE_DOCUMENT,
		'disk_documents_type_spreadsheet' => Disk\FilePicker\Filter::TYPE_SPREADSHEET,
		'disk_documents_type_presentation' => Disk\FilePicker\Filter::TYPE_PRESENTATION,
		'disk_documents_type_board' => Disk\FilePicker\Filter::TYPE_BOARD,
	];

	private const FILE_TYPE_PHRASE_CODES = [
		Disk\FilePicker\Filter::TYPE_DOCUMENT => 'DISK_DOCUMENTS_PRESET_DOCUMENTS',
		Disk\FilePicker\Filter::TYPE_SPREADSHEET => 'DISK_DOCUMENTS_PRESET_SPREADSHEETS',
		Disk\FilePicker\Filter::TYPE_PRESENTATION => 'DISK_DOCUMENTS_PRESET_PRESENTATIONS',
		Disk\FilePicker\Filter::TYPE_BOARD => 'DISK_DOCUMENTS_PRESET_BOARDS',
	];

	protected $paginationName = 'nav';

	private $userId;
	private $storage;
	private $nowTime;
	private $fullFormatWithoutSec;

	private Disk\Type\DocumentGridVariant $variant = Disk\Type\DocumentGridVariant::All;
	private ?array $analytics = null;
	private bool $openEditInsteadOfPreview = false;

	public function __construct($component = null)
	{
		parent::__construct($component);
		$this->userId = (int)$this->getUser()->getId();
	}

	public function getUserId(): int
	{
		return $this->userId;
	}

	public function prepareParams()
	{
		if (empty($this->arParams['USER_ID']))
		{
			$this->errorCollection[] = new Error('Empty USER_ID parameter.');
		}
		elseif ($this->arParams['USER_ID'] !== $this->getUserId())
		{
			$error = new Error('Documents owner is not a current user.', self::ERROR_COULD_NOT_VIEW_DOCUMENTS);
			$this->errorCollection->setError($error);
		}

		if ($this->getUserId() <= 0)
		{
			$this->errorCollection[] = new Error('Documents owner is not specified.');
		}
		elseif (!($storage = Driver::getInstance()->getStorageByUserId($this->getUserId())))
		{
			$this->errorCollection[] = new Error('User storage is not found.');
		}
		else
		{
			$this->storage = $storage;
		}

		$this->arResult['VARIANT'] = Disk\Type\DocumentGridVariant::All;
		if (isset($this->arParams['VARIANT']) && ($this->arParams['VARIANT'] instanceof Disk\Type\DocumentGridVariant))
		{
			$this->variant = $this->arParams['VARIANT'];
			$this->arResult['VARIANT'] = $this->arParams['VARIANT'];
		}
		$this->arResult['IS_BOARDS_PAGE'] = $this->variant === Disk\Type\DocumentGridVariant::FlipchartList;
		if ($this->arResult['IS_BOARDS_PAGE'])
		{
			$this->arResult['HIDE_BUTTONS'] = true;
		}

		$this->analytics = $this->arParams['ANALYTICS'] ?? ['c_element' => 'docs_page'];

		return parent::prepareParams();
	}

	protected function canOpenEditInsteadOfPreview(): bool
	{
		return
			OfficeEditorAvailability::isAvailable()
			&& (
				Disk\Document\Vibeoffice\Feature::servesPortalEditing()
				|| (new Disk\Document\OnlyOffice\Bitrix24Scenario())->canUseEdit()
			)
		;
	}

	public function prepareItems(array $files, array $visibleColumns = []): array
	{
		$items = [];
		$driver = Driver::getInstance();
		$urlManager = $driver->getUrlManager();
		$securityContext = $this->storage->getCurrentUserSecurityContext();

		if ($securityContext instanceof Disk\Security\DiskSecurityContext)
		{
			$securityContext->preloadOperationsForObjects($files);
		}

		$this->preloadExternalLinkAccess($files, $visibleColumns);

		$this->nowTime = time() + CTimeZone::getOffset();
		$this->fullFormatWithoutSec = preg_replace('/:s$/', '', CDatabase::dateFormatToPHP(CSite::GetDateFormat("FULL")));
		$this->openEditInsteadOfPreview = $this->canOpenEditInsteadOfPreview();

		/* @var Disk\File $file */
		foreach ($files as $file)
		{
			/** @var Main\Type\DateTime $activityTime */
			$activityTime = $file->getExtra()->get('ACTIVITY_TIME');
			$timestampActivity = $activityTime->toUserTime()->getTimestamp();
			$timestampCreate = $file->getCreateTime()->toUserTime()->getTimestamp();
			$timestampUpdate = $file->getUpdateTime()->toUserTime()->getTimestamp();

			$fileId = $file->getId();
			$item = [
				'ID' => $file->getExtra()->get('TRACKED_OBJECT_ID'),
				'NAME' => $file->getName(),
				'SIZE' => $file->getSize(),
				'FILE_SIZE' => $file->getSize(),
				'CREATED_BY' => (in_array('CREATED_BY', $visibleColumns) ? [
					'ID' => $file->getCreateUser()->getId(),
					'URL' => $file->getCreateUser()->getDetailUrl(),
					'AVATAR_HTML' => $file->getCreateUser()->renderAvatar(),
					'NAME' => htmlspecialcharsbx($file->getCreateUser()->getFormattedName()),
				] : null),
				'UPDATED_BY' => (in_array('UPDATED_BY', $visibleColumns) ? [
					'ID' => $file->getUpdatedBy(),
					'URL' => $file->getUpdateUser()->getDetailUrl(),
					'AVATAR_HTML' => $file->getUpdateUser()->renderAvatar(),
					'NAME' => htmlspecialcharsbx($file->getUpdateUser()->getFormattedName()),
				] : null),
				'CREATE_TIME' => $this->getRelativeTime($timestampCreate),
				'UPDATE_TIME' => $this->getRelativeTime($timestampUpdate),
				'ACTIVITY_TIME' => $this->getRelativeTime($timestampActivity),
				'CONTENT_TYPE' => $file->getExtra()->get('FILE_CONTENT_TYPE'),
				'WIDTH' => $file->getExtra()->get('FILE_WIDTH'),
				'HEIGHT' => $file->getExtra()->get('FILE_HEIGHT'),
				'EXT' => $file->getExtension(),
				'TYPE' => $file->getType(),
				'object' => $file,
				'OPEN_DOCUMENT_LINK' => $this->getUrlManager()->getUrlForViewBoard($file, false, $this->variant === DocumentGridVariant::FlipchartList ? 'boards_page' : 'docs_page'),
			];

			$canDownload = $file->canDownload($securityContext);

			$sourceUrl = $canDownload
				? $urlManager->getUrlForDownloadFile($file)
				: $urlManager->getUrlForShowFile($file)
			;

			$sourceUri = new Main\Web\Uri($sourceUrl);

			if ($fileId && !empty($item['FILE_CONTENT_TYPE']))
			{
				$attr = Disk\Ui\FileAttributes::buildByFileData([
					'ID' => $file->getFileId(),
					'CONTENT_TYPE' => $item['CONTENT_TYPE'],
					'WIDTH' => $item['WIDTH'],
					'HEIGHT' => $item['HEIGHT'],
					'ORIGINAL_NAME' => $item['NAME'],
					'FILE_SIZE' => $item['FILE_SIZE'],
					FileAttributes::KEY_FILE_OBJECT => $file,
				], $sourceUri);
			}
			else
			{
				$attr = Disk\Ui\FileAttributes::tryBuildByFileId($file->getFileId(), $sourceUri, $file);
			}
			$attachedObjectId = $file->getExtra()->get('ATTACHED_OBJECT_ID');
			$attr
				->setObjectId($fileId)
				->setAttachedObjectId($attachedObjectId)
				->setTitle($item['NAME'])
				->setDownloadDisabled(!$canDownload)
				->usePasswordProtectedStub()
				->addAction([
					'type' => 'download',
				])
				->setUseUnifiedEditLink()
				// A Markdown file opens on a page of its own; an attachment keeps the viewer (see the setter).
				->setMarkdownTabAllowed()
			;

			$documentName = \CUtil::JSEscape($item['NAME']);

			if ($this->openEditInsteadOfPreview)
			{
				$attr->setAttribute('data-open-edit-instead-preview', true);
			}

			if ((int)$file->getTypeFile() === TypeFile::FLIPCHART)
			{
				$isBoardsPage = $this->variant === DocumentGridVariant::FlipchartList;
				$cElementParam = $isBoardsPage ? 'boards_page' : 'docs_page';

				if ($file->supportsUnifiedLink())
				{
					$attr
						->setUnifiedLinkOptions([
							'additionalQueryParams' => [
								'c_element' => $cElementParam,
							],
						])
					;
				}
				else
				{
					if ($attachedObjectId)
					{
						$attachedId = (int)$attachedObjectId;
						$openUrl = Driver::getInstance()->getUrlManager()->getUrlForViewAttachedBoard($file, $attachedId, false, $cElementParam);
					}
					else
					{
						$openUrl = Driver::getInstance()->getUrlManager()->getUrlForViewBoard($file, false, $cElementParam);
					}

					$attr->addAction([
						'type' => 'open',
						'buttonIconClass' => ' ',
						'action' => 'BX.Disk.Viewer.Actions.openInNewTab',
						'params' => [
							'objectId' => $fileId,
							'url' => $openUrl,
						],
					]);
				}
			}
			else
			{
				$attr->addAction([
					'type' => 'edit',
					'action' => 'BX.Disk.Viewer.Actions.runActionDefaultEdit',
					'buttonIconClass' => ' ',
					'params' => [
						'objectId' => $fileId,
						'name' => $documentName,
						'dependsOnService' => null,
					],
					'items' => array_map(static function ($handler) use ($documentName, $fileId) {
						return [
							'text' => $handler['name'],
							'onclick' => "BX.Disk.Viewer.Actions.runActionEdit({name: '{$documentName}', objectId: {$fileId}, serviceCode: '{$handler['code']}'})",
						];
					},  $this->arResult['DOCUMENT_HANDLERS']),
				]);

				if (
					$file->supportsUnifiedLink()
					&& !empty($this->analytics)
					&& Disk\Analytics\Availability::isAvailableForObject($file)
				)
				{
					$attr->setUnifiedLinkOptions([
						'additionalQueryParams' => [
							'analytics' => $this->analytics,
						],
					]);
				}
			}

			$item['ATTRIBUTES'] = $attr;

			$items[] = $item;
		}

		return $items;
	}

	public function getTileSharedObjectIds(array $items): array
	{
		$objectStorageIds = [];
		$storageIds = [];
		foreach ($items as $item)
		{
			$file = $item['object'] ?? null;
			if (!($file instanceof Disk\File) || $file->isLink())
			{
				continue;
			}

			$objectId = (int)$file->getId();
			$storageId = (int)$file->getStorageId();
			if ($objectId <= 0 || $storageId <= 0)
			{
				continue;
			}

			$objectStorageIds[$objectId] = $storageId;
			$storageIds[$storageId] = true;
		}

		if (!$objectStorageIds || $this->getUserId() <= 0)
		{
			return [];
		}

		$userCode = Disk\Sharing::CODE_USER . $this->getUserId();
		$sharingRows = Disk\Sharing::getList([
			'select' => ['REAL_OBJECT_ID', 'REAL_STORAGE_ID'],
			'filter' => [
				'@REAL_OBJECT_ID' => array_keys($objectStorageIds),
				'@REAL_STORAGE_ID' => array_keys($storageIds),
				'!=STATUS' => Disk\Sharing::STATUS_IS_DECLINED,
				[
					'LOGIC' => 'OR',
					'=TO_ENTITY' => $userCode,
					'=FROM_ENTITY' => $userCode,
				],
			],
		]);

		$sharedObjectIds = [];
		while ($sharing = $sharingRows->fetch())
		{
			$objectId = (int)$sharing['REAL_OBJECT_ID'];
			$storageId = (int)$sharing['REAL_STORAGE_ID'];
			if (isset($objectStorageIds[$objectId]) && $objectStorageIds[$objectId] === $storageId)
			{
				$sharedObjectIds[$objectId] = true;
			}
		}

		return $sharedObjectIds;
	}

	protected function getRelativeTime(int $time): string
	{
		if (($this->nowTime - $time > 158400))
		{
			return formatDate($this->fullFormatWithoutSec, $time, $this->nowTime);
		}

		return formatDate('x', $time, $this->nowTime);
	}

	private function getVariantFilter(): array
	{
		return match($this->variant) {
			Disk\Type\DocumentGridVariant::FlipchartList => [
				'TRACKED_OBJECT.TYPE_FILE' => TypeFile::FLIPCHART,
			],
			Disk\Type\DocumentGridVariant::DocumentsList => [
				'TRACKED_OBJECT.TYPE_FILE' => [
					TypeFile::DOCUMENT,
					TypeFile::FLIPCHART,
				],
			],
			Disk\Type\DocumentGridVariant::All => [],
			default => [],
		};
	}

	/**
	 * The categories of the files come in the filter under the id of their field, see getFileTypeFilter():
	 * they are no field of the ORM. The database tells a category as the classifier of the file picker does, so
	 * a page of a category is a page of the list like any other.
	 */
	public function getItems(array $filter, ?Main\UI\PageNavigation $pageNavigation, array $sorting, array $visibleColumns = []): array
	{
		$fileTypeFilter = null;
		if (array_key_exists(self::FILTER_FILE_TYPE_FIELD_ID, $filter))
		{
			$fileTypeFilter = $this->createFileTypeFilter((array)$filter[self::FILTER_FILE_TYPE_FIELD_ID]);
			unset($filter[self::FILTER_FILE_TYPE_FIELD_ID]);
			// a value the field does not offer finds nothing rather than drops the condition
			if ($fileTypeFilter === null)
			{
				return [[], false];
			}
		}

		$aliases = array_flip(array_intersect(['UPDATE_USER' => 'UPDATED_BY', 'CREATE_USER' => 'CREATED_BY'], $visibleColumns));
		$variantFilter = $this->getVariantFilter();

		$queryFilter = [
			'TRACKED_OBJECT.USER_ID' => $this->getUserId(),
			'DELETED_TYPE' => Disk\Internals\ObjectTable::DELETED_TYPE_NONE,
			'TYPE' => Disk\Internals\ObjectTable::TYPE_FILE,
		] + $filter + $variantFilter;
		$runtime = $this->getAccessFilterFields($filter);
		if ($fileTypeFilter !== null)
		{
			// nested, so no key of the category takes the place of a key of the filter
			$queryFilter[] = $fileTypeFilter->getObjectQueryFilter();
			if ($fileTypeFilter->needsRuntimeFileTypeFiltering())
			{
				$runtime[] = $this->buildFileTypeField($fileTypeFilter);
				$queryFilter[] = ['==' . self::FILE_TYPE_FIELD => true];
			}
		}

		$args = [
			'select' => [
				'*',
				'FILE_CONTENT_TYPE' => 'FILE_CONTENT.CONTENT_TYPE',
				'FILE_WIDTH' => 'FILE_CONTENT.WIDTH',
				'FILE_HEIGHT' => 'FILE_CONTENT.HEIGHT',
				'TRACKED_OBJECT_ID' => 'TRACKED_OBJECT.ID',
				'ATTACHED_OBJECT_ID' => 'TRACKED_OBJECT.ATTACHED_OBJECT_ID',
				'ACTIVITY_TIME' => 'TRACKED_OBJECT.UPDATE_TIME',
			],
			'filter' => $queryFilter,
			'with' => $aliases,
			'runtime' => $runtime,
			'order' => $this->getStableSorting($sorting),
		];

		$args += ($pageNavigation ? [
			'limit' => $pageNavigation->getLimit() + 1,
			'offset' => $pageNavigation->getOffset(),
		] : []);

		$items = [];
		$nextPageIsEnable = false;

		$dbRes = Disk\File::getList($args);
		foreach ($dbRes as $row)
		{
			if ($pageNavigation && (count($items) >= $pageNavigation->getLimit()))
			{
				$nextPageIsEnable = true;

				break;
			}
			$items[] = $this->buildListFile($row, $aliases);
		}

		$items = $this->prepareItems($items, $visibleColumns);

		return [array_values($items), $nextPageIsEnable];
	}

	private function buildListFile(array $row, array $aliases): Disk\File
	{
		$model = Disk\File::buildFromRow($row, $aliases);
		$model->getExtra()->set('FILE_CONTENT_TYPE', $row['FILE_CONTENT_TYPE']);
		$model->getExtra()->set('FILE_WIDTH', $row['FILE_WIDTH']);
		$model->getExtra()->set('FILE_HEIGHT', $row['FILE_HEIGHT']);
		$model->getExtra()->set('TRACKED_OBJECT_ID', $row['TRACKED_OBJECT_ID']);
		$model->getExtra()->set('ATTACHED_OBJECT_ID', $row['ATTACHED_OBJECT_ID']);
		$model->getExtra()->set('ACTIVITY_TIME', $row['ACTIVITY_TIME'] ?: new Main\Type\DateTime(0));

		return $model;
	}

	/**
	 * Equal values of the sorting would leave the order of the rows to the database, and the pages could repeat
	 * or skip a file. The file the user tracks is unique for the list, and the direction of the last key keeps
	 * the default sorting in the order of the index of the tracked files.
	 */
	private function getStableSorting(array $sorting): array
	{
		$direction = mb_strtolower((string)end($sorting)) === 'desc' ? 'desc' : 'asc';

		return $sorting + ['TRACKED_OBJECT.OBJECT_ID' => $direction];
	}

	/**
	 * The categories exactly as the classifier of the file picker tells them, in the database: no candidate is read
	 * to be dropped, and LIMIT and OFFSET of the page hold.
	 */
	private function buildFileTypeField(Disk\FilePicker\Filter $fileTypeFilter): Main\ORM\Fields\ExpressionField
	{
		$condition = (new Disk\FilePicker\FileTypeClassifier())->getSqlExpression(
			$fileTypeFilter->getEffectiveFileTypes(),
			'%1$s',
			'%2$s',
		);

		return new Main\ORM\Fields\ExpressionField(
			self::FILE_TYPE_FIELD,
			$condition,
			['NAME', 'TYPE_FILE'],
			['data_type' => 'boolean'],
		);
	}

	/**
	 * The access fields the filter checks, see getAccessFilter(): a list without them builds none. A sharing and
	 * a public link belong to the real object, so an alias the user tracks matches by them too, and EXISTS keeps a file
	 * in one row however many of them match.
	 *
	 * @return Main\ORM\Fields\ExpressionField[]
	 */
	private function getAccessFilterFields(array $filter): array
	{
		$userCode = Disk\Sharing::CODE_USER . $this->getUserId();
		$fields = [];
		if (isset($filter['==' . self::SHARED_FROM_ME_FIELD]))
		{
			// a connection of a file to the own storage goes from the user to the user and counts for neither direction
			$fields[] = $this->buildSharingExistsField(
				self::SHARED_FROM_ME_FIELD,
				Main\ORM\Query\Query::filter()
					->where('FROM_ENTITY', $userCode)
					->whereNot('TO_ENTITY', $userCode)
				,
			);
		}
		if (isset($filter['==' . self::SHARED_TO_ME_FIELD]))
		{
			$fields[] = $this->buildSharedToMeExistsField($userCode);
		}
		if (isset($filter['==' . self::WITH_EXTERNAL_LINK_FIELD]))
		{
			$fields[] = $this->buildExternalLinkExistsField();
		}

		return $fields;
	}

	/**
	 * A sharing names the real object together with the storage the object lives in: a sharing left from a storage
	 * the object lived in before is not a sharing of it.
	 */
	private function buildSharingExistsField(
		string $name,
		Main\ORM\Query\Filter\ConditionTree $direction,
	): Main\ORM\Fields\ExpressionField
	{
		$conditions = Main\ORM\Query\Query::buildFilterSql(
			Disk\Internals\SharingTable::getEntity(),
			Main\ORM\Query\Query::filter()
				->where($direction)
				->whereNot('STATUS', Disk\Internals\SharingTable::STATUS_IS_DECLINED)
			,
		);

		$helper = Main\Application::getConnection()->getSqlHelper();
		// buildFilterSql() names the columns after the table
		$sharing = $helper->quote(Disk\Internals\SharingTable::getTableName());
		$objects = $helper->quote(Disk\Internals\ObjectTable::getTableName());
		$realObject = $helper->quote('REAL_OBJECT');
		[$id, $storageId, $realObjectId, $realStorageId] = array_map(
			$helper->quote(...),
			['ID', 'STORAGE_ID', 'REAL_OBJECT_ID', 'REAL_STORAGE_ID'],
		);

		return new Main\ORM\Fields\ExpressionField(
			$name,
			"EXISTS(SELECT 1 FROM {$sharing}"
				. " INNER JOIN {$objects} {$realObject} ON {$realObject}.{$id} = {$sharing}.{$realObjectId}"
				. " AND {$realObject}.{$storageId} = {$sharing}.{$realStorageId}"
				. " WHERE {$sharing}.{$realObjectId} = %s AND " . $this->escapeExpression($conditions) . ')',
			['REAL_OBJECT_ID'],
			['data_type' => 'boolean'],
		);
	}

	/**
	 * A file is shared with the user by a sharing of the file or of a folder holding it, see
	 * buildSharingExistsField() for the storage a sharing names. Someone else shares it with the user, or the user
	 * connects a folder of a foreign storage to the own storage: such a connection goes from the user to the user and
	 * names the folder, so it shares the files others have created there, while the connection of the file itself
	 * counts for neither direction. A file another member sends to a chat of the user is shared with the user with no
	 * sharing at all, see getSentToMyChatSql(). Each of them only tells why the file is shared with the user, and the
	 * file is while the user can read it, see getReadableByMeSql().
	 */
	private function buildSharedToMeExistsField(string $userCode): Main\ORM\Fields\ExpressionField
	{
		$sharingEntity = Disk\Internals\SharingTable::getEntity();
		$ownStorageId = (int)$this->storage->getId();
		$incoming = Main\ORM\Query\Query::buildFilterSql(
			$sharingEntity,
			Main\ORM\Query\Query::filter()
				->where('TO_ENTITY', $userCode)
				->whereNot('STATUS', Disk\Internals\SharingTable::STATUS_IS_DECLINED)
			,
		);
		$fromOthers = Main\ORM\Query\Query::buildFilterSql(
			$sharingEntity,
			Main\ORM\Query\Query::filter()->whereNot('FROM_ENTITY', $userCode),
		);
		$connectedFromForeignStorage = Main\ORM\Query\Query::buildFilterSql(
			$sharingEntity,
			Main\ORM\Query\Query::filter()
				->where('FROM_ENTITY', $userCode)
				->where('LINK_STORAGE_ID', $ownStorageId)
				->whereNot('REAL_STORAGE_ID', $ownStorageId)
			,
		);
		$createdByOthers = Main\ORM\Query\Query::buildFilterSql(
			Disk\Internals\ObjectTable::getEntity(),
			Main\ORM\Query\Query::filter()->whereNot('CREATED_BY', $this->getUserId()),
		);

		$helper = Main\Application::getConnection()->getSqlHelper();
		// buildFilterSql() names the columns after the table
		$sharing = $helper->quote(Disk\Internals\SharingTable::getTableName());
		$paths = $helper->quote(Disk\Internals\ObjectPathTable::getTableName());
		$objects = $helper->quote(Disk\Internals\ObjectTable::getTableName());
		$path = $helper->quote('SHARED_PATH');
		$sharedObject = $helper->quote('SHARED_OBJECT');
		[$id, $storageId, $realObjectId, $realStorageId, $parentId, $objectId, $depthLevel] = array_map(
			$helper->quote(...),
			['ID', 'STORAGE_ID', 'REAL_OBJECT_ID', 'REAL_STORAGE_ID', 'PARENT_ID', 'OBJECT_ID', 'DEPTH_LEVEL'],
		);

		// the tree keeps a path of depth 0 from every object to itself, so the sharing of the file matches as well
		$expression = "EXISTS(SELECT 1 FROM {$paths} {$path}"
			. " INNER JOIN {$sharing} ON {$sharing}.{$realObjectId} = {$path}.{$parentId}"
			. " INNER JOIN {$objects} {$sharedObject} ON {$sharedObject}.{$id} = {$sharing}.{$realObjectId}"
			. " AND {$sharedObject}.{$storageId} = {$sharing}.{$realStorageId}"
			. " INNER JOIN {$objects} ON {$objects}.{$id} = {$path}.{$objectId}"
			. " WHERE {$path}.{$objectId} = %s AND " . $this->escapeExpression($incoming)
			. ' AND (' . $this->escapeExpression($fromOthers)
			. ' OR (' . $this->escapeExpression($connectedFromForeignStorage)
			. " AND {$path}.{$depthLevel} > 0 AND " . $this->escapeExpression($createdByOthers) . ')))';
		$buildFrom = ['REAL_OBJECT_ID'];

		$sentToMyChat = $this->getSentToMyChatSql();
		if ($sentToMyChat !== null)
		{
			$expression = "({$expression} OR {$sentToMyChat})";
			$buildFrom[] = 'REAL_OBJECT_ID';
		}
		$expression = "({$expression} AND {$this->getReadableByMeSql()})";
		$buildFrom[] = 'REAL_OBJECT_ID';

		return new Main\ORM\Fields\ExpressionField(
			self::SHARED_TO_ME_FIELD,
			$expression,
			$buildFrom,
			['data_type' => 'boolean'],
		);
	}

	/**
	 * A file another member sends to a chat lands in the folder of the chat in the storage of the messenger, and the
	 * members read it by the access code of the chat: no sharing names it. The right is the one the list checks, see
	 * DiskSecurityContext::getSqlExpressionForList(), the simple rights of the closest object with rights of its own,
	 * and only the code of a chat the user holds gives it. The tables of the messenger are not read: without the
	 * messenger there is no storage of it, and nothing matches.
	 *
	 * @return string|null an expression of the real object as %s, null when no task reads
	 */
	private function getSentToMyChatSql(): ?string
	{
		$readableTaskIds = Driver::getInstance()->getRightsManager()->getReadableTaskIds();
		if (empty($readableTaskIds))
		{
			return null;
		}

		$userId = $this->getUserId();
		$createdByOthers = Main\ORM\Query\Query::buildFilterSql(
			Disk\Internals\ObjectTable::getEntity(),
			Main\ORM\Query\Query::filter()->whereNot('CREATED_BY', $userId),
		);
		// the name of the class is a string, the messenger is not loaded for it
		$ofMessenger = Main\ORM\Query\Query::buildFilterSql(
			Disk\Internals\StorageTable::getEntity(),
			Main\ORM\Query\Query::filter()->where('ENTITY_TYPE', \Bitrix\Im\Disk\ProxyType\Im::class),
		);
		$readable = Main\ORM\Query\Query::buildFilterSql(
			Disk\Internals\RightTable::getEntity(),
			Main\ORM\Query\Query::filter()->whereIn('TASK_ID', $readableTaskIds),
		);
		$ofChat = Main\ORM\Query\Query::buildFilterSql(
			Disk\Internals\SimpleRightTable::getEntity(),
			Main\ORM\Query\Query::filter()->whereLike('ACCESS_CODE', Disk\Sharing::CODE_CHAT . '%'),
		);
		$heldByUser = Main\ORM\Query\Query::buildFilterSql(
			Main\UserAccessTable::getEntity(),
			Main\ORM\Query\Query::filter()->where('USER_ID', $userId),
		);

		$helper = Main\Application::getConnection()->getSqlHelper();
		// buildFilterSql() names the columns after the table
		$objects = $helper->quote(Disk\Internals\ObjectTable::getTableName());
		$storages = $helper->quote(Disk\Internals\StorageTable::getTableName());
		$paths = $helper->quote(Disk\Internals\ObjectPathTable::getTableName());
		$rights = $helper->quote(Disk\Internals\RightTable::getTableName());
		$simpleRights = $helper->quote(Disk\Internals\SimpleRightTable::getTableName());
		$userAccess = $helper->quote(Main\UserAccessTable::getTableName());
		$path = $helper->quote('CHAT_PATH');
		[$id, $storageId, $parentId, $objectId, $depthLevel, $accessCode] = array_map(
			$helper->quote(...),
			['ID', 'STORAGE_ID', 'PARENT_ID', 'OBJECT_ID', 'DEPTH_LEVEL', 'ACCESS_CODE'],
		);

		$checkpoint = $helper->getTopSql(
			"SELECT {$path}.{$parentId} FROM {$paths} {$path}"
				. " WHERE {$path}.{$objectId} = {$objects}.{$id}"
				. " AND EXISTS(SELECT 1 FROM {$rights} WHERE {$rights}.{$objectId} = {$path}.{$parentId}"
				. ' AND ' . $this->escapeExpression($readable) . ')'
				. " ORDER BY {$path}.{$depthLevel} ASC",
			1,
		);

		return "EXISTS(SELECT 1 FROM {$objects}"
			. " INNER JOIN {$storages} ON {$storages}.{$id} = {$objects}.{$storageId}"
			. " WHERE {$objects}.{$id} = %s AND " . $this->escapeExpression($createdByOthers)
			. ' AND ' . $this->escapeExpression($ofMessenger)
			. " AND EXISTS(SELECT 1 FROM {$simpleRights}"
			. " INNER JOIN {$userAccess} ON {$userAccess}.{$accessCode} = {$simpleRights}.{$accessCode}"
			. " WHERE {$simpleRights}.{$objectId} = ({$checkpoint})"
			. ' AND ' . $this->escapeExpression($ofChat)
			. ' AND ' . $this->escapeExpression($heldByUser) . '))';
	}

	/**
	 * The user reads the real object by the right every list of the module checks: a sharing, a connection or a chat
	 * left without it gives nothing to read. The access codes are the ones the user holds as the list reads them.
	 *
	 * @return string an expression of the real object as %s
	 */
	private function getReadableByMeSql(): string
	{
		$helper = Main\Application::getConnection()->getSqlHelper();
		$objects = $helper->quote(Disk\Internals\ObjectTable::getTableName());
		$readObject = $helper->quote('READ_OBJECT');
		[$id, $createdBy] = array_map($helper->quote(...), ['ID', 'CREATED_BY']);

		$readable = (new Disk\Security\DiskSecurityContext($this->getUserId()))->getSqlExpressionForList(
			"{$readObject}.{$id}",
			"{$readObject}.{$createdBy}",
		);

		return "EXISTS(SELECT 1 FROM {$objects} {$readObject} WHERE {$readObject}.{$id} = %s"
			. ' AND (' . $this->escapeExpression($readable) . '))';
	}

	/**
	 * A live link made by hand, whoever has made it. A link of a service scenario is not a public link of a user.
	 */
	private function buildExternalLinkExistsField(): Main\ORM\Fields\ExpressionField
	{
		$conditions = Main\ORM\Query\Query::buildFilterSql(
			Disk\Internals\ExternalLinkTable::getEntity(),
			Main\ORM\Query\Query::filter()
				->where(ExternalLinkLiveness::aliveFilter(''))
				->where('TYPE', Disk\Internals\ExternalLinkTable::TYPE_MANUAL)
				->where(
					Main\ORM\Query\Query::filter()
						->logic('or')
						->whereNull('SCENARIO')
						->where('SCENARIO', '')
					,
				)
			,
		);

		$helper = Main\Application::getConnection()->getSqlHelper();
		// buildFilterSql() names the columns after the table
		$links = $helper->quote(Disk\Internals\ExternalLinkTable::getTableName());
		$objectId = $helper->quote('OBJECT_ID');

		return new Main\ORM\Fields\ExpressionField(
			self::WITH_EXTERNAL_LINK_FIELD,
			"EXISTS(SELECT 1 FROM {$links} WHERE {$links}.{$objectId} = %s AND "
				. $this->escapeExpression($conditions) . ')',
			['REAL_OBJECT_ID'],
			['data_type' => 'boolean'],
		);
	}

	/** An expression of the ORM is a sprintf() format: a ready SQL keeps its percent signs only as %%. */
	private function escapeExpression(string $sql): string
	{
		return str_replace('%', '%%', $sql);
	}

	private function getGridHeadersByDefault()
	{
		$columns = array_map(function($item) {
			return $item['id'];
			}, array_filter($this->getGridHeaders(), function($item) {
				return $item['default'] === true;
		}));

		return $columns;
	}

	public function getGridHeaders(array $sorting = [])
	{
		$result = [
			[
				'id' => 'ID',
				'name' => 'ID',
				'sort' => 'TRACKED_OBJECT.ID',
				'first_order' => 'asc',
				'prevent_default' => false,
			],
			[
				'id' => 'NAME',
				'name' => Main\Localization\Loc::getMessage('DISK_DOCUMENTS_HEADER_FILE_NAME'),
				'default' => true,
				'sort' => 'NAME',
				'editable' => true,
				'first_order' => 'asc',
				'prevent_default' => true,
			],
			[
				'id' => 'ACTIVITY_TIME',
				'name' => Main\Localization\Loc::getMessage('DISK_DOCUMENTS_HEADER_ACTIVITY'),
				'default' => true,
				'sort' => 'ACTIVITY_TIME',
				'first_order' => 'desc',
			],
			[
				'id' => 'FILE_SIZE',
				'name' => Main\Localization\Loc::getMessage('DISK_DOCUMENTS_HEADER_FILE_SIZE'),
				'sort' => 'SIZE',
				'first_order' => 'desc',
			],
			[
				'id' => 'CREATE_TIME',
				'name' => Main\Localization\Loc::getMessage('DISK_DOCUMENTS_HEADER_CREATE_TIME'),
				'sort' => 'CREATE_TIME',
				'first_order' => 'desc',
			],
			[
				'id' => 'CREATED_BY',
				'name' => Main\Localization\Loc::getMessage('DISK_DOCUMENTS_HEADER_CREATED_BY'),
				'default' => true,
			],
			[
				'id' => 'UPDATE_TIME',
				'name' => Main\Localization\Loc::getMessage('DISK_DOCUMENTS_HEADER_UPDATE_TIME'),
				'sort' => 'UPDATE_TIME',
				'first_order' => 'desc',
			],
			[
				'id' => 'UPDATED_BY',
				'name' => Main\Localization\Loc::getMessage('DISK_DOCUMENTS_HEADER_UPDATED_BY'),
			],
			[
				'id' => 'SHARED',
				'name' => Main\Localization\Loc::getMessage('DISK_DOCUMENTS_HEADER_SHARED'),
				'default' => true,
			],
		];
		if (Disk\Configuration::isEnabledManualExternalLink() || Disk\Configuration::isEnabledBoardExternalLink())
		{
			$result[] = [
				'id' => 'EXTERNAL_LINK',
				'name' => Main\Localization\Loc::getMessage('DISK_DOCUMENTS_HEADER_EXTERNAL_LINK'),
				'default' => true,
				'class' => 'external-link-header',
			];
		}

		if (!empty($sorting))
		{
			$result = array_map(function($item) use ($sorting) {
				if (isset($item['sort']) && array_key_exists($item['sort'], $sorting))
				{
					$item['color'] = \Bitrix\Main\Grid\Column\Color::BLUE;
				}

				return $item;
			}, $result);
		}

		return $result;
	}

	private function getFilterDefinition(): array
	{
		$result = [];
		$result['NAME'] = [
			'id' => 'NAME',
			'name' => Main\Localization\Loc::getMessage('DISK_DOCUMENTS_FILTER_FILE_NAME'),
			'type' => 'string',
			'default' => true,
		];

		// /disk/all/ keeps the legacy filter
		if ($this->variant === Disk\Type\DocumentGridVariant::All)
		{
			return $result;
		}

		$result['CREATE_TIME'] = [
			'id' => 'CREATE_TIME',
			'name' => Main\Localization\Loc::getMessage('DISK_DOCUMENTS_FILTER_CREATE_TIME'),
			'type' => 'date',
			'time' => true,
			'default' => false,
		];
		$result['UPDATE_TIME'] = [
			'id' => 'UPDATE_TIME',
			'name' => Main\Localization\Loc::getMessage('DISK_DOCUMENTS_FILTER_UPDATE_TIME'),
			'type' => 'date',
			'time' => true,
			'default' => false,
		];
		$result['CREATED_BY'] = $this->getUserFilterField(
			'CREATED_BY',
			Main\Localization\Loc::getMessage('DISK_DOCUMENTS_FILTER_CREATED_BY'),
			true,
		);
		$result['UPDATED_BY'] = $this->getUserFilterField(
			'UPDATED_BY',
			Main\Localization\Loc::getMessage('DISK_DOCUMENTS_FILTER_UPDATED_BY'),
			false,
		);

		if ($this->variant === Disk\Type\DocumentGridVariant::DocumentsList)
		{
			$result[self::FILTER_FILE_TYPE_FIELD_ID] = $this->getFileTypeFilterField();
		}

		$result['SHARED'] = [
			'id' => 'SHARED',
			'name' => Main\Localization\Loc::getMessage('DISK_DOCUMENTS_FILTER_SHARED'),
			'type' => 'list',
			'default' => true,
			'items' => [
				self::FILTER_SHARED_FROM_ME =>
					Main\Localization\Loc::getMessage('DISK_DOCUMENTS_FILTER_SHARED_FROM_ME'),
				self::FILTER_SHARED_TO_ME =>
					Main\Localization\Loc::getMessage('DISK_DOCUMENTS_FILTER_SHARED_TO_ME'),
			],
		];
		$result['WITH_EXTERNAL_LINK'] = [
			'id' => 'WITH_EXTERNAL_LINK',
			'name' => Main\Localization\Loc::getMessage('DISK_DOCUMENTS_FILTER_WITH_EXTERNAL_LINK'),
			'type' => 'list',
			'default' => true,
			'items' => [
				self::FILTER_WITH_EXTERNAL_LINK => Main\Localization\Loc::getMessage('DISK_DOCUMENTS_FILTER_YES'),
			],
		];

		return $result;
	}

	private function getUserFilterField(string $fieldId, ?string $name, bool $isDefault): array
	{
		return [
			'id' => $fieldId,
			'name' => $name,
			'type' => 'entity_selector',
			'default' => $isDefault,
			'params' => [
				'multiple' => true,
				'dialogOptions' => [
					'context' => 'DISK_DOCUMENTS_FILTER_' . $fieldId,
					'entities' => [
						[
							'id' => 'user',
							'options' => [
								'inviteEmployeeLink' => false,
							],
						],
					],
				],
			],
		];
	}

	private function getFileTypeFilterField(): array
	{
		$items = [];
		foreach (self::FILE_TYPE_PHRASE_CODES as $fileType => $phraseCode)
		{
			$items[$fileType] = Main\Localization\Loc::getMessage($phraseCode);
		}

		return [
			'id' => self::FILTER_FILE_TYPE_FIELD_ID,
			'name' => Main\Localization\Loc::getMessage('DISK_DOCUMENTS_FILTER_FILE_TYPE'),
			'type' => 'list',
			'default' => true,
			'params' => [
				'multiple' => true,
			],
			'items' => $items,
		];
	}

	private function getFilterPresets(): array
	{
		if ($this->variant === Disk\Type\DocumentGridVariant::All)
		{
			return [];
		}

		$presets = [
			'disk_documents_my' => [
				'name' => Main\Localization\Loc::getMessage('DISK_DOCUMENTS_PRESET_MY'),
				'default' => false,
				'fields' => [
					'CREATED_BY' => [$this->getUserId()],
				],
			],
			'disk_documents_public' => [
				'name' => Main\Localization\Loc::getMessage('DISK_DOCUMENTS_PRESET_PUBLIC'),
				'default' => false,
				'fields' => [
					'WITH_EXTERNAL_LINK' => self::FILTER_WITH_EXTERNAL_LINK,
				],
			],
			'disk_documents_shared_to_me' => [
				'name' => Main\Localization\Loc::getMessage('DISK_DOCUMENTS_PRESET_SHARED_TO_ME'),
				'default' => false,
				'fields' => [
					'SHARED' => self::FILTER_SHARED_TO_ME,
				],
			],
			'disk_documents_shared_from_me' => [
				'name' => $this->getSharedFromMePresetName(),
				'default' => false,
				'fields' => [
					'SHARED' => self::FILTER_SHARED_FROM_ME,
				],
			],
		];

		if ($this->variant === Disk\Type\DocumentGridVariant::DocumentsList)
		{
			foreach (self::FILE_TYPE_BY_PRESET_ID as $presetId => $fileType)
			{
				$presets[$presetId] = [
					'name' => Main\Localization\Loc::getMessage(self::FILE_TYPE_PHRASE_CODES[$fileType]),
					'default' => false,
					'fields' => [
						self::FILTER_FILE_TYPE_FIELD_ID => [$fileType],
					],
				];
			}
		}

		return $presets;
	}

	private function getSharedFromMePresetName(): ?string
	{
		// getPersonalGender() turns an unknown gender into 'M', so the common phrase would never be shown
		$gender = Disk\User::loadById($this->getUserId())?->getPersonalGenderExact();

		return match ($gender) {
			'F' => Main\Localization\Loc::getMessage('DISK_DOCUMENTS_PRESET_SHARED_FROM_ME_F'),
			'M' => Main\Localization\Loc::getMessage('DISK_DOCUMENTS_PRESET_SHARED_FROM_ME_M'),
			default => Main\Localization\Loc::getMessage('DISK_DOCUMENTS_PRESET_SHARED_FROM_ME'),
		};
	}

	private function getFilterId(): string
	{
		return match ($this->variant) {
			Disk\Type\DocumentGridVariant::DocumentsList => self::DOCUMENTS_FILTER_ID,
			Disk\Type\DocumentGridVariant::FlipchartList => self::BOARDS_FILTER_ID,
			default => self::LEGACY_FILTER_ID,
		};
	}

	private function prepareFilterOptions(): Main\UI\Filter\Options
	{
		$filterId = $this->getFilterId();
		$presets = $this->getFilterPresets();
		if ($filterId === self::LEGACY_FILTER_ID)
		{
			return new Main\UI\Filter\Options($filterId, $presets);
		}

		$this->copyLegacyFilterOptions();
		(new Disk\Ui\FilterPresetSynchronizer())->addMissingPresets($filterId, $presets);

		$filterOptions = new Main\UI\Filter\Options($filterId, $presets);
		$this->appendPresetFieldsToDefaultFilter($filterOptions, $presets);

		return $filterOptions;
	}

	/**
	 * The first visit of either section copies the legacy settings into both sections at once, so the section
	 * opened later does not follow the changes made in between. The legacy settings stay as they are.
	 */
	private function copyLegacyFilterOptions(): void
	{
		$userId = $this->getUserId();
		$targetFilterIds = [];
		foreach ([self::DOCUMENTS_FILTER_ID, self::BOARDS_FILTER_ID] as $filterId)
		{
			if (empty(CUserOptions::GetOption(self::FILTER_OPTIONS_CATEGORY, $filterId, [], $userId)))
			{
				$targetFilterIds[] = $filterId;
			}
		}

		if (empty($targetFilterIds))
		{
			return;
		}

		// the source is chosen the way Options::fetchOptions() does
		$legacyOptions = CUserOptions::GetOption(self::FILTER_OPTIONS_CATEGORY, self::LEGACY_FILTER_ID, [], $userId);
		if (empty($legacyOptions))
		{
			$legacyOptions = CUserOptions::GetOption(
				self::COMMON_FILTER_OPTIONS_CATEGORY,
				self::LEGACY_FILTER_ID,
				[],
				0,
			);
		}

		if (!is_array($legacyOptions) || empty($legacyOptions))
		{
			return;
		}

		foreach ($targetFilterIds as $filterId)
		{
			$options = $legacyOptions;
			if ($filterId === self::BOARDS_FILTER_ID)
			{
				$options = $this->removeLegacyFileType($options);
			}
			CUserOptions::SetOption(self::FILTER_OPTIONS_CATEGORY, $filterId, $options, false, $userId);
		}
	}

	/**
	 * The boards have no field to clear a saved legacy file type, yet the query reads every saved condition.
	 * Only the condition goes: the presets keep their names and other conditions.
	 */
	private function removeLegacyFileType(array $options): array
	{
		if (!is_array($options['filters'] ?? null))
		{
			return $options;
		}

		foreach ($options['filters'] as $presetId => $preset)
		{
			if (!is_array($preset))
			{
				continue;
			}

			if (is_array($preset['fields'] ?? null))
			{
				unset($options['filters'][$presetId]['fields'][self::LEGACY_FILE_TYPE_FIELD_ID]);
			}

			if (is_string($preset['filter_rows'] ?? null))
			{
				$rows = array_diff(explode(',', $preset['filter_rows']), [self::LEGACY_FILE_TYPE_FIELD_ID]);
				$options['filters'][$presetId]['filter_rows'] = implode(',', $rows);
			}
		}

		return $options;
	}

	/**
	 * main.ui.filter shows the saved fields of the default filter instead of the default fields of the definition.
	 * The fields of the presets join them once per filter, so a field the user removes later stays removed.
	 */
	private function appendPresetFieldsToDefaultFilter(Main\UI\Filter\Options $filterOptions, array $presets): void
	{
		$filterId = $filterOptions->getId();
		$userId = $this->getUserId();
		$markedFilterIds = CUserOptions::GetOption('disk', self::FILTER_FIELDS_MARKER_NAME, [], $userId);
		$markedFilterIds = is_array($markedFilterIds) ? $markedFilterIds : [];
		if (!empty($markedFilterIds[$filterId]))
		{
			return;
		}

		$defaultFilter = $filterOptions->getFilterSettings(Main\UI\Filter\Options::DEFAULT_FILTER);
		// the common settings of the filter are not the user's to migrate
		if (is_array($defaultFilter) && Main\UI\Filter\Options::hasOptions($filterId))
		{
			$rows = $this->getPresetRows($defaultFilter);
			$missingRows = array_diff($this->getPresetFieldIds($presets), $rows);
			if (!empty($missingRows))
			{
				// setFilterSettings() would clear the values saved for the default filter
				$filterOptions->setFilterRows(
					Main\UI\Filter\Options::DEFAULT_FILTER,
					implode(',', [...$rows, ...$missingRows]),
				);
				$filterOptions->save();
			}
		}

		$markedFilterIds[$filterId] = true;
		CUserOptions::SetOption('disk', self::FILTER_FIELDS_MARKER_NAME, $markedFilterIds, false, $userId);
	}

	/**
	 * The fields of the form of a saved preset, read the way main.ui.filter does.
	 *
	 * @return string[]
	 */
	private function getPresetRows(array $preset): array
	{
		if (is_string($preset['filter_rows'] ?? null))
		{
			return explode(',', $preset['filter_rows']);
		}

		$fields = is_array($preset['fields'] ?? null) ? $preset['fields'] : [];

		return array_values(Main\UI\Filter\Options::getRowsFromFields($fields));
	}

	/**
	 * @return string[] the fields the presets fill, in the order of the definition
	 */
	private function getPresetFieldIds(array $presets): array
	{
		$fieldIds = [];
		foreach ($presets as $preset)
		{
			foreach (array_keys($preset['fields']) as $fieldId)
			{
				$fieldIds[$fieldId] = true;
			}
		}

		return array_keys(array_intersect_key($this->getFilterDefinition(), $fieldIds));
	}

	private function getFilter()
	{
		$filterOptions = $this->prepareFilterOptions();
		$definition = $this->getFilterDefinition();
		$rawFilter = $filterOptions->getFilter($definition);

		$filter = [];

		if (!empty($rawFilter['FIND']) && trim($rawFilter['FIND']) <> '')
		{
			$fulltextContent = Disk\Search\FullTextBuilder::create()
				->addText(trim($rawFilter['FIND']))
				->getSearchValue()
			;

			if ($fulltextContent && Main\Search\Content::canUseFulltextSearch($fulltextContent))
			{
				if (Disk\Search\Reindex\HeadIndex::isReady() && empty($rawFilter['SEARCH_BY_CONTENT']))
				{
					$filter["*HEAD_INDEX.SEARCH_INDEX"] = $fulltextContent;
				}
				elseif
				(
					!empty($rawFilter['SEARCH_BY_CONTENT'])
					&& Disk\Configuration::allowUseExtendedFullText()
					&& Disk\Search\Reindex\ExtendedIndex::isReady()
				)
				{
					$filter[] = (new Disk\Search\SearchFilterBuilder())->buildExtendedIndexFilter(
						trim($rawFilter['FIND']),
						$fulltextContent,
					);
				}
				elseif
				(
					(!empty($rawFilter['SEARCH_BY_CONTENT']) || !Disk\Search\Reindex\HeadIndex::isReady())
					&& Disk\Search\Reindex\BaseObjectIndex::isReady()
				)
				{
					$filter["*SEARCH_INDEX"] = $fulltextContent;
				}
			}
			if (empty($filter))
			{
				$filter['%NAME'] = [trim($rawFilter['FIND'])];
			}
		}

		if (!empty($rawFilter['NAME']) && trim($rawFilter['NAME']) <> '')
		{
			$filter['%NAME'][] = trim($rawFilter['NAME']);
		}
		// the boards have no file type field to clear a condition that came from elsewhere
		if (
			isset($rawFilter[self::LEGACY_FILE_TYPE_FIELD_ID])
			&& $this->variant !== Disk\Type\DocumentGridVariant::FlipchartList
		)
		{
			$filter['TYPE_FILE'] = $rawFilter['TYPE_FILE'];
			if (in_array(Disk\TypeFile::DOCUMENT, $filter['TYPE_FILE']))
			{
				$filter['TYPE_FILE'][] = Disk\TypeFile::PDF;
				$filter['TYPE_FILE'][] = Disk\TypeFile::KNOWN;
			}
		}

		// main.ui.filter returns whatever a request has saved: only the fields of the section are read
		$filter += $this->getPropertyFilter($rawFilter, $definition);
		$filter += $this->getAccessFilter($rawFilter, $definition);
		$filter += $this->getFileTypeFilter($rawFilter, $definition);

		return $filter;
	}

	/**
	 * The categories go to getItems() as the field gives them, an empty field sets no condition.
	 */
	private function getFileTypeFilter(array $rawFilter, array $definition): array
	{
		if (!isset($definition[self::FILTER_FILE_TYPE_FIELD_ID]))
		{
			return [];
		}

		$value = $rawFilter[self::FILTER_FILE_TYPE_FIELD_ID] ?? null;
		$fileTypes = array_values(array_filter(
			is_array($value) ? $value : [$value],
			static fn(mixed $fileType): bool => $fileType !== null && $fileType !== '',
		));

		return empty($fileTypes) ? [] : [self::FILTER_FILE_TYPE_FIELD_ID => $fileTypes];
	}

	/**
	 * The categories of the classifier of the file picker. Only the ones the field offers make a condition.
	 *
	 * @return Disk\FilePicker\Filter|null null for a value the field does not offer
	 */
	private function createFileTypeFilter(array $fileTypes): ?Disk\FilePicker\Filter
	{
		foreach ($fileTypes as $fileType)
		{
			if (!is_string($fileType) || !isset(self::FILE_TYPE_PHRASE_CODES[$fileType]))
			{
				return null;
			}
		}

		$result = Disk\FilePicker\Filter::create(Disk\FilePicker\Filter::OBJECT_TYPE_FILES, [], $fileTypes);
		if (!$result->isSuccess())
		{
			return null;
		}

		$fileTypeFilter = $result->getData()['filter'] ?? null;

		return $fileTypeFilter instanceof Disk\FilePicker\Filter ? $fileTypeFilter : null;
	}

	/**
	 * A date of the form is the wall clock of the user, the platform turns it into a moment. A value that is not
	 * a date or not an id of a user sets no condition.
	 */
	private function getPropertyFilter(array $rawFilter, array $definition): array
	{
		$filter = [];
		foreach (['CREATE_TIME', 'UPDATE_TIME'] as $fieldId)
		{
			if (!isset($definition[$fieldId]))
			{
				continue;
			}

			foreach (['>=' => '_from', '<=' => '_to'] as $operation => $suffix)
			{
				$moment = $this->parseFilterMoment($rawFilter[$fieldId . $suffix] ?? null);
				if ($moment !== null)
				{
					$filter[$operation . $fieldId] = $moment;
				}
			}
		}

		foreach (['CREATED_BY', 'UPDATED_BY'] as $fieldId)
		{
			$userIds = isset($definition[$fieldId]) ? $this->parseFilterUserIds($rawFilter[$fieldId] ?? null) : [];
			if (!empty($userIds))
			{
				$filter['@' . $fieldId] = $userIds;
			}
		}

		return $filter;
	}

	/**
	 * The fields are checked by the runtime fields of getAccessFilterFields(): a true value of a boolean expression
	 * goes into WHERE as the expression itself.
	 */
	private function getAccessFilter(array $rawFilter, array $definition): array
	{
		$filter = [];

		$shared = isset($definition['SHARED']) ? $this->parseFilterInt($rawFilter['SHARED'] ?? null) : null;
		$sharedField = match ($shared) {
			self::FILTER_SHARED_FROM_ME => self::SHARED_FROM_ME_FIELD,
			self::FILTER_SHARED_TO_ME => self::SHARED_TO_ME_FIELD,
			default => null,
		};
		if ($sharedField !== null)
		{
			$filter['==' . $sharedField] = true;
		}

		if (
			isset($definition['WITH_EXTERNAL_LINK'])
			&& $this->parseFilterInt($rawFilter['WITH_EXTERNAL_LINK'] ?? null) === self::FILTER_WITH_EXTERNAL_LINK
		)
		{
			$filter['==' . self::WITH_EXTERNAL_LINK_FIELD] = true;
		}

		return $filter;
	}

	private function parseFilterMoment(mixed $value): ?Main\Type\DateTime
	{
		if (!is_string($value) || trim($value) === '')
		{
			return null;
		}

		try
		{
			return Main\Type\DateTime::createFromUserTime($value);
		}
		catch (Main\ObjectException)
		{
			return null;
		}
	}

	/**
	 * @return int[]
	 */
	private function parseFilterUserIds(mixed $value): array
	{
		$userIds = [];
		foreach (is_array($value) ? $value : [$value] as $item)
		{
			$userId = $this->parseFilterInt($item);
			if ($userId > 0)
			{
				$userIds[$userId] = $userId;
			}
		}

		return array_values($userIds);
	}

	private function parseFilterInt(mixed $value): ?int
	{
		if (is_int($value))
		{
			return $value;
		}

		return is_string($value) && preg_match('/^[0-9]+$/D', $value) === 1 ? (int)$value : null;
	}

	/**
	 * @return DocumentHandler[]
	 */
	public function listCloudHandlersForCreatingFile()
	{
		$handlers = [];
		if (Disk\Configuration::canCreateFileByCloud())
		{
			$documentHandlersManager = Driver::getInstance()->getDocumentHandlersManager();
			foreach ($documentHandlersManager->getHandlersForCreatingFile() as $handler)
			{
				$handlers[] = [
					'code' => $handler::getCode(),
					'name' => $handler::getName(),
					'supportsUnifiedLink' => $handler->supportsUnifiedLink(),
				];
			}
		}
		$handlers[] = [
			'code' => Disk\Document\LocalDocumentController::getCode(),
			'name' => Disk\Document\LocalDocumentController::getName(),
			'supportsUnifiedLink' => false,
		];

		return $handlers;
	}

	protected function processActionDefault()
	{
		if ($this->errorCollection->getErrorByCode(self::ERROR_COULD_NOT_VIEW_DOCUMENTS))
		{
			$this->includeComponentTemplate('error_ownership');

			return;
		}
		if (!$this->errorCollection->isEmpty())
		{
			ShowError(implode('<br>', $this->errorCollection->getValues()));

			return;
		}

		$this->arResult['GRID_ID'] = 'diskDocumentsGrid';
		$this->arResult['FILTER_ID'] = $this->getFilterId();
		$this->arResult['PATH_TO_DISK'] = $this->storage->getProxyType()->getBaseUrlFolderList();
		$this->arResult['PATH_TO_TRASHCAN_LIST'] = $this->storage->getProxyType()->getBaseUrlTashcanList();

		$gridOptions = new Main\Grid\Options($this->arResult['GRID_ID']);
		$sorting = $gridOptions->GetSorting(['sort' => ['ACTIVITY_TIME' => 'desc']]);
		$navParams = $gridOptions->GetNavParams();

		$pageNavigation = new Main\UI\PageNavigation($this->paginationName);
		$pageNavigation
			->setPageSize($navParams['nPageSize'])
			->allowAllRecords(false)
		;
		if ($this->request->get('grid_action') === 'more' && $this->request->get('grid_id') === $gridOptions->getId())
		{
			$pageNavigation->setCurrentPage($this->request->get($this->paginationName));
		}
		else
		{
			$pageNavigation->initFromUri();
		}

		$this->arResult['DOCUMENT_HANDLERS'] = $this->listCloudHandlersForCreatingFile();
		$filterData = $this->getFilter();
		[$this->arResult['ITEMS'], $nextPage] = $this->getItems(
			$filterData,
			$pageNavigation,
			$sorting['sort'],
			$gridOptions->GetVisibleColumns() ?: $this->getGridHeadersByDefault(),
		);

		$pageNavigation
			->setRecordCount(
				$pageNavigation->getOffset()
				+ count($this->arResult['ITEMS'])
				+ ($nextPage ? 1 : 0),
			)
		;
		$this->arResult['SORT'] = $sorting['sort'];
		$this->arResult['SORT_VARS'] = $sorting['vars'];
		$this->arResult['HEADERS'] = $this->getGridHeaders($this->arResult['SORT']);
		$this->arResult['FILTER'] = $this->getFilterDefinition();
		$this->arResult['FILTER_PRESETS'] = $this->getFilterPresets();
		$this->arResult['NAV_OBJECT'] = $pageNavigation;
		$this->arResult['ENABLE_NEXT_PAGE'] = $nextPage;
		$this->arResult['CURRENT_PAGE'] = $pageNavigation->getCurrentPage();

		$this->arResult['GRID_VIEW'] = [
			'MODE' => null,
			'VIEW_SIZE' => null,
		];
		$this->arResult['IS_FILTER_SET'] = !empty($filterData);
		$options = CUserOptions::GetOption('disk', 'documents');
		if (isset($options['viewMode']) && $options['viewMode'] === 'tile')
		{
			$this->arResult['GRID_VIEW']['MODE'] = 'tile';
			$this->arResult['GRID_VIEW']['VIEW_SIZE'] = $options['viewSize'];
		}

		$this->arResult['STORAGE'] = $this->storage;

		$this->arResult['CLASS_COMPONENT'] = $this;

		$this->arResult['BOARDS_GUIDE'] = [
			'ID' => $this->getBoardsGuideId(),
			'IS_VIEWED' => $this->isBoardsGuideViewed(),
			'IS_BOARDS_PAGE' => $this->variant === DocumentGridVariant::FlipchartList,
		];

		$this->arResult['ANALYTICS'] = $this->analytics;

		$this->includeComponentTemplate();

		if ($this->variant == Disk\Type\DocumentGridVariant::FlipchartList)
		{
			Main\Application::getInstance()->addBackgroundJob(function() {
				$cSection = $this->request->getQuery('c_section');
				if (in_array($cSection, ['left_menu','promo_popup']))
				{
					$event = new AnalyticsEvent('open_section', 'boards', 'boards');
					$event
						->setSection($cSection)
						->send()
					;
				}
			});
		}
	}

	public function getErrors()
	{
		return $this->errorCollection->toArray();
	}

	public function getErrorByCode($code)
	{
		return $this->errorCollection->getErrorByCode($code);
	}

	public function configureActions()
	{
		return [];
	}

	public function formatRows($rows)
	{
		$arResult = $this->arResult;

		return array_map(
			function($row) use ($arResult)
			{
				//region Data for name field
				$urlManager = Driver::getInstance()->getUrlManager();
				/* @var Disk\File $file */
				$file = $row['object'];

				$nameSpecialChars = htmlspecialcharsbx($row['NAME']);

				$lockedBy = null;
				$inlineStyleLockIcon = 'style="display:none;"';

				if (Disk\Configuration::isEnabledObjectLock() && $file->getLock())
				{
					$lockedBy = $file->getLock()->getCreatedBy();
					$inlineStyleLockIcon = '';
				}
				$iconClass = Disk\Ui\Icon::getIconClassByObject($file, $row['IS_SHARED']);
				// The flag comes from the already built attributes: a link is decided there by the original
				$passwordBadgePlaceholder = '';
				if (
					$row['ATTRIBUTES'] instanceof FileAttributes
					&& $row['ATTRIBUTES']->issetAttribute(FileAttributes::ATTRIBUTE_PASSWORD_PROTECTED)
					&& Main\Config\Feature::isEnabled(PasswordProtectedBadgeFlag::class)
				)
				{
					$passwordBadgePlaceholder = '<span class="js-disk-password-badge-placeholder"'
						. ' data-test-id="disk-documents-row-password-badge-' . (int)$row['ID'] . '"></span>';
				}
				//endregion
				$arResult['justCounter'] = $arResult['justCounter'] + 1;

				$fileNameFormatted = <<<HTML
					<span class="bx-disk-folder-title" style='cursor: pointer;' id="disk_obj_{$row['ID']}" data-testid="disk-documents-row-title" {$row['ATTRIBUTES']}>
						{$nameSpecialChars}
					</span>
HTML;

				return [
					'id' => $row['ID'],
					'data' => [
						'ID' => $row['ID'],
						'NAME' => $row['NAME'],
						'FILE_SIZE' => $row['FILE_SIZE'],
						'CREATED_BY' => $row['CREATED_BY']['ID'],
						'UPDATED_BY' => $row['UPDATED_BY']['ID'],
						'FILE_CONTENT_TYPE' => $file->getExtra()->get('FILE_CONTENT_TYPE'),
					],
					'columnClasses' =>[
						'EXTERNAL_LINK' => 'main-grid-cell-external-link',
					],
					'columns' => [
						'ID' => $row['ID'],
						'NAME' => <<<HTML
	<table class="bx-disk-object-name"><tr>
		<td style="width: 45px;">
			<div data-object-id="{$row['ID']}" class="bx-file-icon-container-small {$iconClass}">
				<div id="lock-anchor-created-{$row['ID']}" {$inlineStyleLockIcon} class="js-lock-icon js-disk-locked-document-tooltip disk-locked-document-block-icon-small-list disk-locked-document-block-icon-small-folder" data-lock-created-by="{$lockedBy}"></div>
			</div>
		</td>
		<td>
			{$fileNameFormatted}
			{$passwordBadgePlaceholder}
		</td>
	</tr></table>
HTML
						,
						'FILE_SIZE' => \CFile::formatSize($row['FILE_SIZE']),
						'CREATED_BY' => <<<HTML
<div class="bx-disk-user-link disk-documents-grid-user">
	{$row['CREATED_BY']['AVATAR_HTML']}
	<a class="disk-documents-grid-user-link" target='_blank' href="{$row['CREATED_BY']['URL']}" data-testid="disk-documents-row-created-by-link">{$row['CREATED_BY']['NAME']}</a>
</div>
HTML
						,
						'UPDATED_BY' => <<<HTML
<div class="bx-disk-user-link disk-documents-grid-user">
	{$row['UPDATED_BY']['AVATAR_HTML']}
	<a class="disk-documents-grid-user-link" target='_blank' href="{$row['UPDATED_BY']['URL']}" data-testid="disk-documents-row-updated-by-link">{$row['UPDATED_BY']['NAME']}</a>
</div>
HTML
						,
						'ACTIVITY_TIME' => $row['ACTIVITY_TIME'],
						'CREATE_TIME' => $row['CREATE_TIME'],
						'UPDATE_TIME' => $row['UPDATE_TIME'],
						'SHARED' => <<<HTML
<div class="bx-disk-sharing" id="bx-disk-user-shared-{$row['ID']}" data-testid="disk-documents-cell-shared" aria-busy="true">
	<script>BX.ready(function(){
		BX.Disk.Documents.showShared({$row['ID']}, BX('bx-disk-user-shared-{$row['ID']}'));
	});</script>
</div>
HTML
						,
						'EXTERNAL_LINK' => $this->getHtmlForExternalLink($row, $file)
						,
					],
					'actions' => [[
						'id' => 'loader',
						'className' => 'disk-documents-menu-loader',
						'focusable' => false,
						'dataset' => ['preventCloseContextMenu' => true],
						'html' => '<svg class="disk-documents-circular" viewBox="25 25 50 50">
									   <circle class="disk-documents-path" cx="50" cy="50" r="20" fill="none" stroke-miterlimit="10"/>
									   <circle class="disk-documents-inner-path" cx="50" cy="50" r="20" fill="none" stroke-miterlimit="10"/>
									</svg>',
					]],
					'attrs' => [],
				];
			}, $arResult['ITEMS']);
	}

	private function getHtmlForExternalLink(array $row, Disk\File $file): string
	{
		if ($this->shouldShowCellForExternalLink($file))
		{
			return <<<HTML
<div class="bx-disk-external-link" id="bx-disk-external-link-{$row['ID']}" data-testid="disk-documents-cell-external-link" aria-busy="true">
	<div class=" disk-control-external-link disk-control-external-link-skeleton--active">
		<div class="disk-control-external-link-btn">
			<span class="ui-switcher --air ui-switcher-off">
				<span class="ui-switcher-cursor"></span>
				<span class="ui-switcher-disabled"></span>
			</span>
		</div>
		<div class="disk-control-external-link-main">
			<div class="disk-control-external-link-skeleton"></div>
		</div>
	</div>
	<script>BX.ready(function(){
		BX.Disk.Documents.showExternalLink({$row['ID']}, BX('bx-disk-external-link-{$row['ID']}'));
	});</script>
</div>
HTML;
		}

		return '';
	}

	/**
	 * Warms up the contexts the cells of the external link read, so that a cell does not load rights
	 * and access levels of the unified link per row.
	 *
	 * @param Disk\File[] $files
	 */
	private function preloadExternalLinkAccess(array $files, array $visibleColumns): void
	{
		if (!in_array('EXTERNAL_LINK', $visibleColumns, true))
		{
			return;
		}

		if (!Disk\Configuration::isEnabledManualExternalLink() && !Disk\Configuration::isEnabledBoardExternalLink())
		{
			return;
		}

		$realObjectsByStorageId = [];
		$storagesById = [];
		foreach ($files as $file)
		{
			if (!$file instanceof Disk\BaseObject)
			{
				continue;
			}

			$realObject = $file->getRealObject();
			$storage = $realObject?->getStorage();
			if (!$storage)
			{
				continue;
			}

			$storageId = (int)$storage->getId();
			$storagesById[$storageId] = $storage;
			$realObjectsByStorageId[$storageId][(int)$realObject->getId()] = $realObject;
		}

		foreach ($realObjectsByStorageId as $storageId => $realObjects)
		{
			$securityContext = $storagesById[$storageId]->getCurrentUserSecurityContext(true);
			if (!$securityContext instanceof Disk\Security\SecurityContext)
			{
				continue;
			}

			// A context that checks the unified link preloads its access levels together with the operations.
			$securityContext->preloadOperationsForObjects(array_values($realObjects));
		}
	}

	private function shouldShowCellForExternalLink(Disk\File $file): bool
	{
		$fileType = (int)$file->getTypeFile();

		$isAllowedByFileType = match ($fileType) {
			TypeFile::FLIPCHART => Disk\Configuration::isEnabledBoardExternalLink(),
			default => Disk\Configuration::isEnabledManualExternalLink(),
		};

		if (!$isAllowedByFileType)
		{
			return false;
		}

		$realFile = $file->getRealObject();
		$securityContext = $realFile->getStorage()?->getCurrentUserSecurityContext(true);

		if (!$securityContext)
		{
			return false;
		}

		return $realFile->canManageExternalLink($securityContext);
	}

	private function getBoardsGuideId(): string
	{
		if ($this->variant === DocumentGridVariant::FlipchartList)
		{
			return 'boards-guide-on-boards-page';
		}

		return 'boards-guide-on-documents-page';
	}

	private function isBoardsGuideViewed(): bool
	{
		$user = $this->getUser();
		if ($user instanceof CUser)
		{
			return (new UiTour($this->getBoardsGuideId()))->isViewed($this->getUser()->getId());
		}

		return false;
	}
}
