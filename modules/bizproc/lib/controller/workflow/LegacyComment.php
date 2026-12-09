<?php

namespace Bitrix\Bizproc\Controller\Workflow;

use Bitrix\Bizproc;
use Bitrix\Bizproc\Api\Request\WorkflowAccessService\CanViewTimelineRequest;
use Bitrix\Bizproc\Api\Service\WorkflowAccessService;
use Bitrix\Bizproc\Api\Service\WorkflowLegacyCommentService;
use Bitrix\Main\Engine\ActionFilter\Attribute\Rule\Csrf;
use Bitrix\Main\Engine\ActionFilter\FilterType;
use Bitrix\Main\HttpResponse;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\UI\Toolbar\Facade\Toolbar;

/**
 * The comments a process accumulated in the forum before the discussion moved to the chat: a slider that
 * only shows them.
 *
 * The markup goes out as it is and not as a json payload, because the slider opens the action by its url
 * and puts whatever comes back into its own frame; hence the prefilters of a page request rather than of an
 * ajax one.
 */
class LegacyComment extends Bizproc\Controller\Base
{
	private const ENTITY_TYPE = 'WF';
	private const XML_ID_PREFIX = 'WF_';
	private const PROFILE_URL_TEMPLATE = '/company/personal/user/#user_id#/';

	/**
	 * A < E < I < M < Q < U < Y, the ladder of the forum: M is "start a topic" and the one the three old
	 * ways into the accumulated comments pass. Without it an administrator of the forum is handed Y, which
	 * is moderation - the actions of hiding and showing a message, and a listing that no longer drops the
	 * unapproved ones.
	 */
	private const COMMENTS_PERMISSION = 'M';

	#[Csrf(type: FilterType::DisablePrefilter)]
	public function getAction(string $workflowId): ?HttpResponse
	{
		$userId = (int)($this->getCurrentUser()?->getId());

		// The rule of the discussion of a process while the portal has switched over to the chat, the check of
		// the old storage while it has not: one place answers for all three old ways into the accumulated
		// comments.
		$accessResponse = (new WorkflowAccessService())->canViewLegacyComments(
			new CanViewTimelineRequest($workflowId, $userId),
		);
		if (!$accessResponse->isSuccess())
		{
			// The refusal has to end the action: an HttpResponse returned after it would reach the browser
			// verbatim, and the queued error would be dropped along the way.
			$this->addErrors($accessResponse->getErrors());

			return null;
		}

		if (!(new WorkflowLegacyCommentService())->hasLegacyComments($workflowId))
		{
			return null;
		}

		$response = new HttpResponse();
		$response->setContent($this->renderComments($workflowId));

		return $response;
	}

	private function renderComments(string $workflowId): string
	{
		if (!Loader::includeModule('forum') || !Loader::includeModule('ui'))
		{
			return '';
		}

		global $APPLICATION;

		// a slider over an action, and not a page of the portal: there is nothing to pin to the left menu
		$APPLICATION->SetTitle(Loc::getMessage('BIZPROC_CONTROLLER_WORKFLOW_LEGACY_COMMENT_TITLE'));
		Toolbar::deleteFavoriteStar();

		return (string)$APPLICATION->includeComponent(
			'bitrix:ui.sidepanel.wrapper',
			'',
			[
				'RETURN_CONTENT' => true,
				'POPUP_COMPONENT_NAME' => 'bitrix:forum.comments',
				'POPUP_COMPONENT_TEMPLATE_NAME' => '',
				'POPUP_COMPONENT_PARAMS' => $this->commentsComponentParams($workflowId),
				'IFRAME_MODE' => true,
			],
		);
	}

	/** Kept apart from the call so that the parameters the slider is built with can be asserted as they are. */
	private function commentsComponentParams(string $workflowId): array
	{
		return [
			'FORUM_ID' => \CBPHelper::getForumId(),
			'ENTITY_TYPE' => self::ENTITY_TYPE,
			'ENTITY_ID' => \CBPStateService::getWorkflowIntegerId($workflowId),
			'ENTITY_XML_ID' => self::XML_ID_PREFIX . $workflowId,
			'PERMISSION' => self::COMMENTS_PERMISSION,
			'SHOW_POST_FORM' => 'N',
			'SHOW_RATING' => 'N',
			'SHOW_LINK_TO_MESSAGE' => 'N',
			'PUBLIC_MODE' => true,
			'URL_TEMPLATES_PROFILE_VIEW' => self::PROFILE_URL_TEMPLATE,
		];
	}
}
