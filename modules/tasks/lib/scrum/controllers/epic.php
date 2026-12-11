<?php

namespace Bitrix\Tasks\Scrum\Controllers;

use Bitrix\Main\Engine\Response\Component;
use Bitrix\Main\Error;
use Bitrix\Main\Grid;
use Bitrix\Main\HttpResponse;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Request;
use Bitrix\Main\Text\HtmlFilter;
use Bitrix\Main\Type\RandomSequence;
use Bitrix\Main\UI\PageNavigation;
use Bitrix\Main\Web\Json;
use Bitrix\Tasks\Integration\SocialNetwork\Group;
use Bitrix\Tasks\Internals\Registry\TaskRegistry;
use Bitrix\Tasks\Internals\Task\Status;
use Bitrix\Tasks\Scrum\Controllers\BaseController;
use Bitrix\Tasks\Scrum\Form\EpicForm;
use Bitrix\Tasks\Scrum\Service\EpicService;
use Bitrix\Tasks\Scrum\Service\ItemService;
use Bitrix\Tasks\Scrum\Service\KanbanService;
use Bitrix\Tasks\Scrum\Service\PushService;
use Bitrix\Tasks\Scrum\Service\TaskService;
use Bitrix\Tasks\Scrum\Service\UserService;
use Bitrix\Tasks\Scrum\Filter\EpicFilter;
use Bitrix\Tasks\Util;
use CUserTypeManager;

class Epic extends BaseController
{
	private CUserTypeManager $userFieldManager;

	public function __construct(Request $request = null)
	{
		parent::__construct($request);

		global $USER_FIELD_MANAGER;
		$this->userFieldManager = $USER_FIELD_MANAGER;
	}

	/**
	 * Creates an epic.
	 *
	 * @return array|null
	 * @throws \Bitrix\Main\LoaderException
	 */
	public function createEpicAction(): ?array
	{
		$post = $this->request->getPostList()->toArray();

		$epic = new EpicForm();

		$epic->setGroupId($post['groupId'] ?? null);
		$epic->setName($post['name'] ?? null);

		if ($epic->getName() === '')
		{
			$this->errorCollection->setError(
				new Error(
					Loc::getMessage('TASKS_SCRUM_EPIC_GRID_NAME_ERROR')
				)
			);

			return null;
		}

		$epic->setDescription($post['description'] ?? null);
		$epic->setCreatedBy($post['createdBy'] ?? $this->userId);

		$color = ($post['color'] ?? null) ? $post['color'] : EpicForm::getDefaultColor();
		$epic->setColor($color);

		$files = (is_array($post['files'] ?? null) ? $post['files'] : []);

		$epicService = new EpicService($this->userId);
		$pushService = (Loader::includeModule('pull') ? new PushService() : null);

		$epic = $epicService->createEpic($epic, $pushService);

		if ($epicService->getErrorByCode(EpicService::ERROR_ACCESS_DENIED))
		{
			$this->errorCollection->setError(
				new Error(
					Loc::getMessage('TASKS_EC_ERROR_ACCESS_DENIED'),
					self::ERROR_ACCESS_DENIED
				)
			);

			return null;
		}

		if ($epicService->getErrors())
		{
			$this->errorCollection->add($epicService->getErrors());

			return null;
		}

		if ($files)
		{
			$epicService->attachFiles($this->userFieldManager, $epic->getId(), $files);

			if ($epicService->getErrors())
			{
				$this->errorCollection->add($epicService->getErrors());

				return null;
			}
		}

		return $epic->toArray();
	}

	/**
	 * Changes an epic.
	 *
	 * @return array|null
	 * @throws \Bitrix\Main\LoaderException
	 */
	public function editEpicAction(): ?array
	{
		$post = $this->request->getPostList()->toArray();

		$epicId = (is_numeric($post['epicId']) ? (int) $post['epicId'] : 0);
		if (!$epicId)
		{
			$this->errorCollection->add([new Error('Epic not found')]);

			return null;
		}

		$epicService = new EpicService($this->userId);
		$pushService = (Loader::includeModule('pull') ? new PushService() : null);

		$epic = $epicService->getEpic($epicId);
		if (!$epic->getId())
		{
			$this->errorCollection->add([new Error('Epic not found')]);

			return null;
		}

		if (!Group::canReadGroupTasks($this->userId, $epic->getGroupId()))
		{
			$this->errorCollection->setError(
				new Error(
					Loc::getMessage('TASKS_EC_ERROR_ACCESS_DENIED'),
					self::ERROR_ACCESS_DENIED
				)
			);

			return null;
		}

		$inputEpic = new EpicForm();

		$inputEpic->setId($epicId);
		$inputEpic->setGroupId($epic->getGroupId());
		$inputEpic->setName($post['name']);
		if ($epic->getName() === '')
		{
			$this->errorCollection->setError(
				new Error(
					Loc::getMessage('TASKS_SCRUM_EPIC_GRID_NAME_ERROR')
				)
			);

			return null;
		}

		$inputEpic->setDescription($post['description']);
		$inputEpic->setModifiedBy($post['modifiedBy'] ?? $this->userId);
		$inputEpic->setColor($post['color']);

		$files = (is_array($post['files'] ?? null) ? $post['files'] : []);

		$epicService->updateEpic($epic->getId(), $inputEpic, $pushService);
		if ($epicService->getErrorByCode(EpicService::ERROR_ACCESS_DENIED))
		{
			$this->errorCollection->setError(
				new Error(
					Loc::getMessage('TASKS_EC_ERROR_ACCESS_DENIED'),
					self::ERROR_ACCESS_DENIED
				)
			);

			return null;
		}

		if ($epicService->getErrors())
		{
			$this->errorCollection->add([new Error('Epic not updated')]);

			return null;
		}

		$epicService->attachFiles($this->getUserFieldManager(), $epic->getId(), $files);
		if ($epicService->getErrors())
		{
			$this->errorCollection->add([new Error('Epic files not attached')]);

			return null;
		}

		return $inputEpic->toArray();
	}

	/**
	 * Returns a component with a list of epics and processes requests for that component.
	 *
	 * @ajaxAction tasks.scrum.epic.list
	 *
	 * @return Component|HttpResponse|string|null
	 * @throws \Bitrix\Main\ArgumentException
	 * @throws \Bitrix\Main\ArgumentTypeException
	 */
	public function listAction()
	{
		$post = $this->request->getPostList()->toArray();

		$groupId = (is_numeric($post['groupId']) ? (int) $post['groupId'] : 0);

		$gridId = (is_string($post['gridId'] ) ? $post['gridId'] : '');

		$isGridRequest = ($this->request->get('grid_id') != null);

		$applyFilter = (isset($post['apply_filter']) && (string)$post['apply_filter'] === 'Y');

		$nav = new PageNavigation('page');
		$nav->allowAllRecords(false)->setPageSize(10)->initFromUri();

		$epicService = new EpicService($this->userId);
		$userService = new UserService();

		$gridOptions = new Grid\Options($gridId);

		$gridVisibleColumns = $gridOptions->getVisibleColumns();
		if (empty($gridVisibleColumns))
		{
			$gridVisibleColumns = ['NAME', 'TAGS', 'TASKS_TOTAL', 'TASKS_COMPLETED', 'USER'];
		}

		$rows = [];
		$epicsList = [];

		$filterFields = [
			'=GROUP_ID' => $groupId,
		];

		$filter = new EpicFilter($this->userId, $groupId);

		if (
			$applyFilter
			|| $filter->isUserFilterApplied()
		)
		{
			$filterFields = array_merge($filterFields, $filter->getFilterFields());
		}

		$queryResult = $epicService->getList(
			[],
			$filterFields,
			$this->getGridOrder($gridOptions),
			$nav
		);
		if ($queryResult)
		{
			while ($data = $queryResult->fetch())
			{
				$epic = new EpicForm();

				$epic->fillFromDatabase($data);

				$epicsList[] = $epic;
			}
		}

		$randomGenerator = new RandomSequence(rand());

		$itemService = new ItemService();

		$canEditEpic = $epicService->canEditEpic($groupId);

		$n = 0;

		/** @var $epicsList EpicForm[] */
		foreach ($epicsList as $epic)
		{
			$n++;
			if ($n > $nav->getPageSize())
			{
				break;
			}

			$usersInfo = $userService->getInfoAboutUsers([$epic->getCreatedBy()]);

			$epicExtensionParams = '"'.$epic->getGroupId().'", "'.$epic->getId().'"';
			$epicExtensionRemoveParams = $epicExtensionParams . ', "'.$gridId.'"';

			$taskIds = $itemService->getTaskIdsByEpicId($epic->getId());

			$columns = [];
			if (in_array('NAME', $gridVisibleColumns))
			{
				$columns['NAME'] = $this->getEpicGridColumnName($epic);
			}
			if (in_array('TAGS', $gridVisibleColumns))
			{
				$columns['TAGS'] = $this->getEpicGridColumnTags($this->userId, $taskIds);
			}
			if (in_array('TASKS_TOTAL', $gridVisibleColumns))
			{
				$columns['TASKS_TOTAL'] = $this->getEpicGridColumnTasksTotal($epic, $taskIds);
			}
			if (in_array('TASKS_COMPLETED', $gridVisibleColumns))
			{
				$columns['TASKS_COMPLETED'] = $this->getEpicGridColumnTasksCompleted($epic, $taskIds);
			}
			if (in_array('USER', $gridVisibleColumns))
			{
				$columns['USER'] = $this->getUserColumn($usersInfo);
			}

			$actions = [
				[
					'text' => Loc::getMessage('TASKS_SCRUM_EPIC_GRID_ACTION_VIEW'),
					'onclick' => 'BX.Tasks.Scrum.Epic.showView('. $epicExtensionParams .');',
				],
			];
			if ($canEditEpic)
			{
				$actions[] = [
					'text' => Loc::getMessage('TASKS_SCRUM_EPIC_GRID_ACTION_EDIT'),
					'onclick' => 'BX.Tasks.Scrum.Epic.showEdit('. $epicExtensionParams .');',
				];
			}
			$actions[] = [
				'text' => Loc::getMessage('TASKS_SCRUM_EPIC_GRID_ACTION_REMOVE'),
				'onclick' => 'BX.Tasks.Scrum.Epic.removeEpic('. $epicExtensionRemoveParams .');',
			];

			$rows[] = [
				'id' => $this->getEpicGridRowId($epic, $randomGenerator),
				'columns' => $columns,
				'actions' => $actions,
			];
		}

		$nav->setRecordCount($nav->getOffset() + $n);

		if ($epicService->getErrors())
		{
			$this->errorCollection->add($epicService->getErrors());

			return null;
		}

		if (
			empty($rows)
			&& !$filter->isUserFilterApplied()
		)
		{
			return '';
		}

		$component = new Component('bitrix:main.ui.grid', '', [
			'GRID_ID' => $gridId,
			'COLUMNS' => $this->getUiGridColumns(),
			'ROWS' => $rows,
			'NAV_OBJECT' => $nav,
			'NAV_PARAMS' => ['SHOW_ALWAYS' => false],
			'SHOW_PAGINATION' => true,
			'SHOW_TOTAL_COUNTER' => false,
			'SHOW_CHECK_ALL_CHECKBOXES' => false,
			'SHOW_ROW_CHECKBOXES' => false,
			'SHOW_SELECTED_COUNTER' => false,
			'ALLOW_COLUMNS_SORT' => true,
			'ALLOW_COLUMNS_RESIZE' => false,
			'ALLOW_INLINE_EDIT' => false,
			'AJAX_MODE' => 'N',
			'AJAX_OPTION_JUMP' => 'N',
			'AJAX_OPTION_STYLE' => 'N',
			'AJAX_OPTION_HISTORY' => 'N'
		]);

		if ($isGridRequest)
		{
			$response = new HttpResponse();
			$content = Json::decode($component->getContent());
			$response->setContent($content['data']['html']);

			return $response;
		}

		return $component;
	}

	/**
	 * Returns a component with a list of tasks and processes requests for that component.
	 *
	 * @return Component|HttpResponse|string|null
	 * @throws \Bitrix\Main\ArgumentException
	 * @throws \Bitrix\Main\ArgumentTypeException
	 */
	public function getTasksListAction()
	{
		$post = $this->request->getPostList()->toArray();

		$groupId = (is_numeric($post['groupId']) ? (int) $post['groupId'] : 0);
		$epicId = (is_numeric($post['epicId']) ? (int) $post['epicId'] : 0);

		$gridId = (is_string($post['gridId'] ) ? $post['gridId'] : '');
		$completed = ($post['completed'] === 'Y');

		$isGridRequest = ($this->request->get('grid_id') != null);

		$nav = new PageNavigation('tasks-lists-navigation');
		$nav->setPageSize(10)->initFromUri();

		$gridOptions = new Grid\Options($gridId);

		$gridVisibleColumns = $gridOptions->getVisibleColumns();
		if (empty($gridVisibleColumns))
		{
			$gridVisibleColumns = ['NAME', 'STORY_POINTS', 'RESPONSIBLE'];
		}

		$epicService = new EpicService($this->userId);
		$taskService = new TaskService($this->userId);
		$itemService = new ItemService();
		$userService = new UserService();

		$epic = $epicService->getEpic($epicId);
		if (!$epic->getId())
		{
			$this->errorCollection->add(
				[
					new Error(Loc::getMessage('TASKS_EC_ERROR_COULD_NOT_READ_EPIC'))
				]
			);

			return null;
		}

		$filter = [
			'GROUP_ID' => $groupId,
			'::SUBFILTER-EPIC' => ['EPIC' => $epic->getId()],
			'CHECK_PERMISSIONS' => 'Y',
			'ONLY_ROOT_TASKS' => 'N',
			'SCRUM_TASKS' => 'Y',
		];
		if ($completed)
		{
			$filter['=STATUS'] = Status::COMPLETED;
		}

		$taskIds = $taskService->getTaskIdsByFilter($filter, $nav);

		(new \Bitrix\Tasks\Access\AccessCacheLoader())->preload($this->userId, $taskIds);

		$itemsStoryPoints = $itemService->getItemsStoryPointsBySourceId($taskIds);

		$randomGenerator = new RandomSequence(rand());

		$rows = [];

		foreach ($taskIds as $taskId)
		{
			$task = TaskRegistry::getInstance()->get($taskId);
			if (!$task)
			{
				continue;
			}

			$columns = [];
			if (in_array('NAME', $gridVisibleColumns))
			{
				$columns['NAME'] = $this->getTaskNameColumn($taskId, $task['TITLE']);
			}
			if (in_array('STORY_POINTS', $gridVisibleColumns))
			{
				$columns['STORY_POINTS'] = $this->getStoryPointsColumn((string)($itemsStoryPoints[$taskId] ?? ''));
			}
			if (in_array('RESPONSIBLE', $gridVisibleColumns))
			{
				$usersInfo = $userService->getInfoAboutUsers([$task['RESPONSIBLE_ID']]);
				$columns['RESPONSIBLE'] = $this->getUserColumn($usersInfo);
			}

			$rows[] = [
				'id' => $taskId . $randomGenerator->randString(2),
				'columns' => $columns,
			];
		}

		if (empty($rows))
		{
			return '';
		}

		$component = new Component('bitrix:main.ui.grid', '', [
			'GRID_ID' => $gridId,
			'COLUMNS' => $this->getUiTasksGridColumns(),
			'ROWS' => $rows,
			'NAV_OBJECT' => $nav,
			'NAV_PARAMS' => ['SHOW_ALWAYS' => false],
			'SHOW_PAGINATION' => true,
			'SHOW_TOTAL_COUNTER' => false,
			'SHOW_CHECK_ALL_CHECKBOXES' => false,
			'SHOW_ROW_CHECKBOXES' => false,
			'SHOW_SELECTED_COUNTER' => false,
			'ALLOW_COLUMNS_SORT' => true,
			'ALLOW_COLUMNS_RESIZE' => false,
			'ALLOW_INLINE_EDIT' => false,
			'AJAX_MODE' => 'N',
			'AJAX_OPTION_JUMP' => 'N',
			'AJAX_OPTION_STYLE' => 'N',
			'AJAX_OPTION_HISTORY' => 'N'
		]);

		if ($isGridRequest)
		{
			$response = new HttpResponse();
			$content = Json::decode($component->getContent());
			$response->setContent($content['data']['html']);

			return $response;
		}

		return $component;
	}

	/**
	 * Returns an epic data.
	 *
	 * @param int $epicId Epic id.
	 * @return array|null
	 */
	public function getEpicAction(int $epicId): ?array
	{
		$epicService = new EpicService();

		$epic = $epicService->getEpic($epicId);
		if (!$epic->getId())
		{
			$this->errorCollection->setError(
				new Error(Loc::getMessage('TASKS_EC_ERROR_COULD_NOT_READ_EPIC'))
			);

			return null;
		}

		if (!Group::canReadGroupTasks($this->userId, $epic->getGroupId()))
		{
			$this->errorCollection->setError(
				new Error(
					Loc::getMessage('TASKS_EC_ERROR_ACCESS_DENIED'),
					self::ERROR_ACCESS_DENIED
				)
			);

			return null;
		}

		$description = (new \CBXSanitizer)->sanitizeHtml($epic->getDescription());

		$userFields = $epicService->getFilesUserField($this->userFieldManager, $epicId);
		if ($epicService->getErrors())
		{
			$this->errorCollection->add($epicService->getErrors());

			return null;
		}

		$taskService = new TaskService($this->userId);
		$outDescription = $taskService->convertDescription($description, $userFields);
		if ($taskService->getErrors())
		{
			$this->errorCollection->add($taskService->getErrors());

			return null;
		}

		$epic->setDescription($outDescription);

		return $epic->toArray() + [
			'canEdit' => (new EpicService($this->userId))->canEditEpic($epic->getGroupId()),
		];
	}

	/**
	 * Removes an epic.
	 *
	 * @param int $epicId Epic id.
	 * @return array|null
	 * @throws \Bitrix\Main\LoaderException
	 */
	public function removeEpicAction(int $epicId): ?array
	{
		$epicService = new EpicService();
		$pushService = (Loader::includeModule('pull') ? new PushService() : null);

		$epic = $epicService->getEpic($epicId);
		if (!$epic->getId())
		{
			$this->errorCollection->setError(
				new Error(Loc::getMessage('TASKS_EC_ERROR_COULD_NOT_READ_EPIC'))
			);

			return null;
		}

		if (
			!Group::canReadGroupTasks($this->userId, $epic->getGroupId())
			|| !Group::can($epic->getGroupId(), Group::ACTION_DELETE_TASKS, $this->userId)
		)
		{
			$this->errorCollection->setError(
				new Error(
					Loc::getMessage('TASKS_EC_ERROR_ACCESS_DENIED'),
					self::ERROR_ACCESS_DENIED
				)
			);

			return null;
		}

		if (!$epicService->removeEpic($epic, $pushService))
		{
			$this->errorCollection->setError(
				new Error(Loc::getMessage('TASKS_EC_ERROR_COULD_NOT_DELETE_EPIC'))
			);

			return null;
		}

		$epicService->deleteFiles($this->getUserFieldManager(), $epic->getId());

		return $epic->toArray();
	}

	/**
	 * Returns the component displaying the description editor.
	 *
	 * @param string $editorId Editor id.
	 * @param int $epicId Epic id.
	 * @return Component|null
	 * @throws \Bitrix\Main\LoaderException
	 */
	public function getDescriptionEditorAction(string $editorId, int $epicId = 0): ?Component
	{
		if (!Loader::includeModule('disk'))
		{
			$this->errorCollection->setError(
				new Error(
					Loc::getMessage('TASKS_EC_ERROR_INCLUDE_MODULE_ERROR'),
					self::ERROR_COULD_NOT_LOAD_MODULE
				)
			);

			return null;
		}

		$post = $this->request->getPostList()->toArray();

		$groupId = (is_numeric($post['groupId']) ? (int) $post['groupId'] : 0);

		$epicService = new EpicService();

		$description = '';

		$epic = $epicService->getEpic($epicId);
		if ($epic->getId() && $epic->getGroupId() === $groupId)
		{
			$description = (new \CBXSanitizer)->sanitizeHtml($epic->getDescription());
		}

		$buttons = ['UploadImage', 'UploadFile', 'CreateLink'];

		$epicService = new EpicService();

		$userFields = $epicService->getFilesUserField($this->userFieldManager, $epicId);
		if ($epicService->getErrors())
		{
			$this->errorCollection->add($epicService->getErrors());

			return null;
		}

		$fileField = $userFields['UF_SCRUM_EPIC_FILES'];

		$params = [
			'FORM_ID' => $editorId,
			'SHOW_MORE' => 'N',
			'PARSER' => [
				'Bold', 'Italic', 'Underline', 'Strike', 'ForeColor', 'FontList', 'FontSizeList',
				'RemoveFormat', 'Quote', 'Code', 'CreateLink', 'Image', 'Table', 'Justify',
				'InsertOrderedList', 'InsertUnorderedList', 'SmileList', 'Source', 'UploadImage', 'MentionUser'
			],
			'BUTTONS' => $buttons,
			'FILES' => [
				'VALUE' => [],
				'DEL_LINK' => '',
				'SHOW' => 'N'
			],

			'TEXT' => [
				'INPUT_NAME' => 'ACTION[0][ARGUMENTS][data][DESCRIPTION]',
				'VALUE' => $description,
				'HEIGHT' => '120px'
			],
			'PROPERTIES' => [],
			'UPLOAD_FILE' => true,
			'UPLOAD_WEBDAV_ELEMENT' => $fileField ?? false,
			'UPLOAD_FILE_PARAMS' => ['width' => 400, 'height' => 400],
			'NAME_TEMPLATE' => Util\Site::getUserNameFormat(),
			'LHE' => [
				'id' => $editorId,
				'iframeCss' => 'body { padding-left: 10px !important; }',
				'fontSize' => '14px',
				'bInitByJS' => false,
				'height' => 100,
				'lazyLoad' => 'N',
				'bbCode' => true,
			]
		];

		return new Component('bitrix:main.post.form', '', $params);
	}

	/**
	 * Returns the component displaying the attached disk files.
	 *
	 * @param int $epicId Epic id.
	 * @return Component|null
	 * @throws \Bitrix\Main\LoaderException
	 */
	public function getEpicFilesAction(int $epicId): ?Component
	{
		if (!Loader::includeModule('disk'))
		{
			$this->errorCollection->setError(
				new Error(
					Loc::getMessage('TASKS_EC_ERROR_INCLUDE_MODULE_ERROR'),
					self::ERROR_COULD_NOT_LOAD_MODULE
				)
			);

			return null;
		}

		$epicService = new EpicService();

		$epic = $epicService->getEpic($epicId);
		if (!$epic->getId())
		{
			$this->errorCollection->setError(
				new Error(Loc::getMessage('TASKS_EC_ERROR_COULD_NOT_READ_EPIC'))
			);

			return null;
		}

		if (!Group::canReadGroupTasks($this->userId, $epic->getGroupId()))
		{
			$this->errorCollection->setError(
				new Error(
					Loc::getMessage('TASKS_EC_ERROR_ACCESS_DENIED'),
					self::ERROR_ACCESS_DENIED
				)
			);

			return null;
		}

		$userFields = $epicService->getFilesUserField($this->userFieldManager, $epicId);
		if ($epicService->getErrors())
		{
			$this->errorCollection->add($epicService->getErrors());

			return null;
		}

		$fileField = $userFields['UF_SCRUM_EPIC_FILES'];

		return new Component(
			'bitrix:system.field.view',
			$fileField['USER_TYPE']['USER_TYPE_ID'],
			[
				'arUserField' => $fileField,
			]
		);
	}

	/**
	 * Returns a data that the application might need.
	 *
	 * @param int $groupId Group id.
	 * @return bool[]|null
	 */
	public function getEpicInfoAction(int $groupId)
	{
		$existsEpic = false;

		$epicService = new EpicService($this->userId);

		$nav = new PageNavigation('epicsInfo');
		$nav->setPageSize(1);

		$queryResult = $epicService->getList(
			['ID'],
			['=GROUP_ID' => $groupId],
			['ID' => 'DESC'],
			$nav
		);
		if ($queryResult)
		{
			if ($queryResult->fetch())
			{
				$existsEpic = true;
			}
		}

		if ($epicService->getErrors())
		{
			$this->errorCollection->add($epicService->getErrors());

			return null;
		}

		return [
			'existsEpic' => $existsEpic
		];
	}

	private function getGridOrder(Grid\Options $gridOptions): array
	{
		$defaultSort = ['NAME' => 'DESC'];

		$sorting = $gridOptions->getSorting(['sort' => $defaultSort]);

		$by = key($sorting['sort']);
		$order = strtoupper(current($sorting['sort'])) === 'ASC' ? 'ASC' : 'DESC';

		$list = [];
		foreach ($this->getUiGridColumns() as $column)
		{
			if (!empty($column['sort']))
			{
				$list[] = $column['sort'];
			}
		}

		if (!in_array($by, $list))
		{
			return $defaultSort;
		}

		return [$by => $order];
	}

	private function getUiGridColumns(): array
	{
		return [
			[
				'id' => 'NAME',
				'name' => Loc::getMessage('TASKS_SCRUM_EPIC_GRID_NAME_SHORT'),
				'default' => true,
				'sort' => 'NAME',
			],
			[
				'id' => 'TAGS',
				'name' => Loc::getMessage('TASKS_SCRUM_EPIC_GRID_TAGS'),
				'default' => true,
			],
			[
				'id' => 'TASKS_TOTAL',
				'name' => Loc::getMessage('TASKS_SCRUM_EPIC_GRID_TASKS_TOTAL'),
				'default' => true,
			],
			[
				'id' => 'TASKS_COMPLETED',
				'name' => Loc::getMessage('TASKS_SCRUM_EPIC_GRID_TASKS_COMPLETED'),
				'default' => true,
			],
			[
				'id' => 'USER',
				'name' => Loc::getMessage('TASKS_SCRUM_EPIC_GRID_USER_SHORT'),
				'default' => true,
			]
		];
	}

	private function getUiTasksGridColumns(): array
	{
		return [
			[
				'id' => 'NAME',
				'name' => Loc::getMessage('TASKS_SCRUM_TASKS_GRID_NAME'),
				'default' => true,
			],
			[
				'id' => 'STORY_POINTS',
				'name' => Loc::getMessage('TASKS_SCRUM_TASKS_GRID_STORY_POINTS'),
				'default' => true,
			],
			[
				'id' => 'RESPONSIBLE',
				'name' => Loc::getMessage('TASKS_SCRUM_TASKS_GRID_ASSIGNEE'),
				'default' => true,
			],
		];
	}

	/**
	 * The random suffix belongs to the existing main.ui.grid contract and must stay as is.
	 */
	protected function getEpicGridRowId(EpicForm $epic, RandomSequence $randomGenerator): string
	{
		return $epic->getId() . $randomGenerator->randString(2);
	}

	protected function getEpicGridColumnName(EpicForm $epic): string
	{
		$color = HtmlFilter::encode($epic->getColor());
		$name = HtmlFilter::encode($epic->getName());

		$button = $this->getEpicGridActionButton(
			epic: $epic,
			action: 'view',
			class: 'tasks-scrum-epic-name-label',
			label: (string)Loc::getMessage(
				'TASKS_SCRUM_EPIC_GRID_NAME_ACTION',
				['#NAME#' => $epic->getName()]
			),
			handler: 'showView',
			escapedContent: $name
		);

		return '
			<div class="tasks-scrum-epic-grid-name">
				<div
					class="tasks-scrum-epic-grid-name-color"
					style="background-color: '.$color.';"
					aria-hidden="true"
				></div>
				'.$button.'
			</div>
		';
	}

	/**
	 * Renders a row action as a native button: keyboard support and the accessible name come for free.
	 * The data attributes are a stable contract for focus restoring after the grid replaces its DOM.
	 * $handler is a BX.Tasks.Scrum.Epic method name, it gets the group and epic ids as arguments.
	 */
	private function getEpicGridActionButton(
		EpicForm $epic,
		string $action,
		string $class,
		string $label,
		string $handler,
		string $escapedContent
	): string
	{
		$arguments = '\''.$epic->getGroupId().'\', \''.$epic->getId().'\'';

		return '
			<button
				type="button"
				class="'.$class.'"
				data-epic-id="'.$epic->getId().'"
				data-action="'.$action.'"
				aria-label="'.HtmlFilter::encode($label).'"
				onclick="BX.Tasks.Scrum.Epic.'.$handler.'('.$arguments.')"
			>'.$escapedContent.'</button>
		';
	}

	private function getEpicGridColumnTags(int $userId, array $taskIds): string
	{
		$taskService = new TaskService($userId);

		$tags = empty($taskIds) ? [] : $taskService->getTagsByTaskIds($taskIds);

		$tagsNodes = [];
		foreach ($tags as $tagName)
		{
			$tagsNodes[] = '<div>'.HtmlFilter::encode($tagName).'</div>';
		}

		return '<div class="tasks-scrum-epic-grid-tags">'.implode('', $tagsNodes).'</div>';
	}

	protected function getEpicGridColumnTasksTotal(EpicForm $epic, array $taskIds): string
	{
		$count = count($taskIds);

		if ($count === 0)
		{
			return $this->getEpicGridEmptyCount();
		}

		return $this->getEpicGridActionButton(
			epic: $epic,
			action: 'tasks',
			class: 'tasks-scrum-epic-grid-tasks-total',
			label: (string)Loc::getMessage(
				'TASKS_SCRUM_EPIC_GRID_TASKS_TOTAL_ACTION',
				['#NAME#' => $epic->getName(), '#COUNT#' => $count]
			),
			handler: 'showTasks',
			escapedContent: (string)$count
		);
	}

	protected function getEpicGridColumnTasksCompleted(EpicForm $epic, array $taskIds): string
	{
		$count = count($this->getFinishedTaskIds($taskIds));

		if ($count === 0)
		{
			return $this->getEpicGridEmptyCount();
		}

		return $this->getEpicGridActionButton(
			epic: $epic,
			action: 'completed-tasks',
			class: 'tasks-scrum-epic-grid-tasks-completed',
			label: (string)Loc::getMessage(
				'TASKS_SCRUM_EPIC_GRID_TASKS_COMPLETED_ACTION',
				['#NAME#' => $epic->getName(), '#COUNT#' => $count]
			),
			handler: 'showCompletedTasks',
			escapedContent: (string)$count
		);
	}

	protected function getFinishedTaskIds(array $taskIds): array
	{
		return (new KanbanService())->extractFinishedTaskIds($taskIds);
	}

	/**
	 * A zero counter stays plain text: nothing to open, so it adds no keyboard stop.
	 */
	private function getEpicGridEmptyCount(): string
	{
		return '<div class="tasks-scrum-epic-grid-empty-count">0</div>';
	}

	private function getUserColumn(array $usersInfo): string
	{
		return '
			<div>
				<a href="'.$usersInfo['pathToUser'].'">'.HtmlFilter::encode($usersInfo['name']).'</a>
			</div>
		';
	}

	/**
	 * Story points are free text up to 255 characters, and the grid prints a column as markup.
	 */
	private function getStoryPointsColumn(string $storyPoints): string
	{
		return HtmlFilter::encode($storyPoints);
	}

	private function getTaskNameColumn(int $taskId, string $name): string
	{
		$escapedName = HtmlFilter::encode($name);
		$accessibleName = HtmlFilter::encode(Loc::getMessage(
			'TASKS_SCRUM_EPIC_J4_OPEN_TASK',
			['#NAME#' => $name]
		));

		return '
			<button
				type="button"
				class="tasks-scrum-epic-task-name"
				data-task-id="' . $taskId . '"
				data-action="open-task"
				aria-label="' . $accessibleName . '"
			>
				' . $escapedName . '
			</button>
		';
	}

	/**
	 * @return \CUserTypeManager|\UfMan
	 */
	private function getUserFieldManager()
	{
		global $USER_FIELD_MANAGER;

		return $USER_FIELD_MANAGER;
	}
}
