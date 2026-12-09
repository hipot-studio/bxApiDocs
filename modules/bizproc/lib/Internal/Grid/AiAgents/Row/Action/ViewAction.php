<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Grid\AiAgents\Row\Action;

use Bitrix\Bizproc\Internal\Grid\AiAgents\AiAgentsActionType;
use Bitrix\Bizproc\Internal\Grid\AiAgents\AiAgentsGridHelper;
use Bitrix\Bizproc\Internal\Grid\AiAgents\Settings\AiAgentsSettings;
use Bitrix\Bizproc\Public\Service\AiAgent\SystemTemplateViewService;
use Bitrix\Main\Config\Option;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\HttpRequest;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Result;
use CBPWorkflowTemplateUser;

/**
 * Opens the system AI-agent template behind a row - the row itself or the origin of a launched copy - in the
 * read-only mode of the editor.
 *
 * Stricter than change-owner on purpose: a row the view makes no sense for and a user without the right to
 * edit templates both get no item at all, never a disabled stub. Both are answered by the admission predicate
 * the editor page and the read actions of the designer ask as well, so the menu cannot offer what the page
 * would refuse.
 */
class ViewAction extends JsGridAction
{
	private const TEST_ATTRIBUTE = 'data-test-id';
	private const TEST_ID = 'bizproc-ai-agents-grid-action-view';

	private readonly SystemTemplateViewService $viewService;

	/** @var array<int, bool> */
	private array $viewRights = [];

	public function __construct(AiAgentsSettings $settings, ?SystemTemplateViewService $viewService = null)
	{
		parent::__construct($settings);

		$this->viewService = $viewService ?? ServiceLocator::getInstance()->get(SystemTemplateViewService::class);
	}

	public static function getId(): string
	{
		return AiAgentsActionType::VIEW->value;
	}

	public function processRequest(HttpRequest $request): ?Result
	{
		return null;
	}

	protected function getText(): string
	{
		return Loc::getMessage('BIZPROC_AI_AGENTS_ACTION_VIEW_TITLE') ?? '';
	}

	/**
	 * @param array{ID: string} $rawFields
	 */
	public function getControl(array $rawFields): ?array
	{
		if (!self::isBpEditorOpen() || !$this->isEnabled($rawFields))
		{
			return null;
		}

		$control = parent::getControl($rawFields);
		if (!isset($control))
		{
			return null;
		}

		// Written out as an attribute for the same reason as in ChangeOwnerAction: a re-read row goes
		// through the camel-case converter of the ajax answer.
		$control['attrs'] = [self::TEST_ATTRIBUTE => self::TEST_ID];

		return $control;
	}

	protected function isEnabled(array $rawFields): bool
	{
		$templateId = $this->extractTemplateId($rawFields);

		return $templateId > 0 && $this->canView($templateId);
	}

	protected function getActionParams(array $rawFields): array
	{
		$templateId = $this->extractTemplateId($rawFields);

		return [
			'templateId' => $templateId,
			'viewUri' => (string)(new AiAgentsGridHelper())->getBizprocDesignerUri([
				'ID' => $templateId,
				'mode' => 'view',
			]),
		];
	}

	protected function getCurrentUserId(): int
	{
		return (int)(new CBPWorkflowTemplateUser(CBPWorkflowTemplateUser::CurrentUser))->getId();
	}

	/** The same gate as the edit item: the view opens the same editor. */
	public static function isBpEditorOpen(): bool
	{
		return Option::get('bizproc', 'designer_v2', 'N') === 'Y';
	}

	/** Memoized per template; the grid warms the whole page in the service up front. */
	private function canView(int $templateId): bool
	{
		return $this->viewRights[$templateId] ??= $this->viewService->canView($templateId, $this->getCurrentUserId());
	}

	private function extractTemplateId(array $rawFields): int
	{
		$templateId = filter_var($rawFields['ID'] ?? '', FILTER_VALIDATE_INT, [
			'options' => [
				'min_range' => 0,
			],
		]);

		return $templateId ?: 0;
	}
}
