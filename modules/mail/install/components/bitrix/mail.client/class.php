<?php

use Bitrix\Mail\Helper\AnalyticsHelper;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main;
use Bitrix\Mail;
use Bitrix\Mail\Helper\LicenseManager;
use Bitrix\Mail\Helper\Config\Feature;
use Bitrix\Mail\Helper\Config\Guide;
use Bitrix\Mail\Helper\Label\LabelsFeature;
use Bitrix\Mail\Service\UndoSend\UndoSendPreference;


if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true) die();

Loc::loadMessages(__FILE__);

class CMailClientComponent extends CBitrixComponent
{
	public function executeComponent()
	{
		global $USER, $APPLICATION;

		if (!Main\Loader::includeModule('mail'))
		{
			$this->includeComponentTemplate('no_module');
			die();
		}

		$toolShowSettings = new Mail\Integration\Intranet\ToolShowSettings();

		if (!$toolShowSettings->isMailAvailable())
		{
			$this->arParams['MAIL_SLIDER_CODE'] = $toolShowSettings->getMailLimitSliderCode();
			$this->includeComponentTemplate('hidden_module');

			return;
		}

		$userPage = \Bitrix\Main\Config\Option::get('socialnetwork', 'user_page', '/company/personal/', SITE_ID);

		if (empty($this->arParams['PATH_TO_USER_CALENDAR_EVENT']))
		{
			$this->arParams['PATH_TO_USER_CALENDAR_EVENT'] = $userPage . 'user/#user_id#/calendar/?EVENT_ID=#event_id#';
		}

		if (empty($this->arParams['PATH_TO_USER_IM_CHAT']))
		{
			$this->arParams['PATH_TO_USER_IM_CHAT'] = '/online/?IM_DIALOG=chat#chat_id#';
		}

		if (empty($this->arParams['PATH_TO_USER_TASKS_TASK']))
		{
			$this->arParams['PATH_TO_USER_TASKS_TASK'] = \Bitrix\Main\Config\Option::get(
				'tasks',
				'paths_task_user_action',
				$userPage . 'user/#user_id#/tasks/task/#action#/#task_id#/',
				SITE_ID
			);
		}

		if (empty($this->arParams['PATH_TO_USER_BLOG_POST']))
		{
			$this->arParams['PATH_TO_USER_BLOG_POST'] = $userPage . 'user/#user_id#/blog/#post_id#/';
		}

		if (empty($this->arParams['PATH_TO_USER_BLOG_POST_EDIT']))
		{
			$this->arParams['PATH_TO_USER_BLOG_POST_EDIT'] = $userPage . 'user/#user_id#/blog/edit/post/#post_id#/';
		}

		$componentPage = '';
		$variables = array();

		if ($this->arParams['SEF_MODE'] == 'Y')
		{
			$defaultUrlTemplates = array(
				'home'             => '',
				'invitation'       => 'invitation/',
				'config'           => 'config/#act#',
				'msg_new'          => 'message/new',
				'blacklist'        => 'blacklist',
				'signatures'       => 'signatures',
				'signature'        => 'signature/#id#',
				'labels'           => 'labels',
				'msg_view'         => 'message/#id#',
				'msg_list'         => 'list/#id#/#start_sync_with_showing_stepper#',
				'config_dirs'      => 'config/dirs',
				'addressbook'      => 'addressbook',
				'mbx_list'         => 'mailbox-list',
				'massconnect'      => 'massconnect',
				'config_permissions' => 'permissions',
				'sentrequests'     => 'sentrequests',
				'drafts'           => 'drafts',
				'scheduled_view'   => 'scheduled/#mailboxId#/#scheduledId#',
				'scheduled'        => 'scheduled/#id#',
				'vacation'         => 'vacation',
			);
		}
		else
		{
			$defaultUrlTemplates = array(
				'home'             => '',
				'config'           => 'page=config&act=#act#',
				'msg_new'          => 'page=msg_new',
				'blacklist'        => 'page=blacklist',
				'signatures'       => 'page=signatures',
				'signature'        => 'page=signature&id=#id#',
				'labels'           => 'page=labels',
				'msg_view'         => 'page=msg_view&id=#id#',
				'msg_list'         => 'page=msg_list&id=#id#&start_sync_with_showing_stepper=#start_sync_with_showing_stepper#',
				'config_dirs'      => 'page=config_dirs',
				'addressbook'      => 'page=addressbook',
				'mbx_list'         => 'page=mailbox-list',
				'massconnect'      => 'page=massconnect',
				'config_permissions' => 'page=permissions',
				'sentrequests'     => 'page=sentrequests',
				'drafts'           => 'page=drafts',
				'scheduled_view'   => 'page=scheduled_view&mailboxId=#mailboxId#&scheduledId=#scheduledId#',
				'scheduled'        => 'page=scheduled&id=#id#',
				'vacation'         => 'page=vacation',
			);
		}

		if ($this->arParams['SEF_MODE'] == 'Y')
		{
			$urlTemplates = \CComponentEngine::makeComponentUrlTemplates(
				$defaultUrlTemplates,
				$this->arParams['SEF_URL_TEMPLATES'] ?? []
			);

			$componentPage = \CComponentEngine::parseComponentPath($this->arParams['SEF_FOLDER'], $urlTemplates, $variables);

			foreach ($urlTemplates as $page => $path)
			{
				$this->arResult['PATH_TO_MAIL_'.mb_strtoupper($page)] = $this->arParams['SEF_FOLDER'] . $path;
			}
		}
		else
		{
			if (!empty($_REQUEST['page']))
				$componentPage = $_REQUEST['page'];

			\CComponentEngine::initComponentVariables(false, array('id'), array(), $variables);

			foreach ($defaultUrlTemplates as $page => $path)
			{
				$this->arResult['PATH_TO_MAIL_'.mb_strtoupper($page)] = $APPLICATION->getCurPage() . '?' . $path;
			}
		}

		if (empty($componentPage) || !array_key_exists($componentPage, $defaultUrlTemplates))
			$componentPage = 'home';

		if ($componentPage === 'invitation')
		{
			$this->includeComponentTemplate('invitation');

			return;
		}

		if ($componentPage === 'sentrequests' && !Feature::isPasswordlessConnectAvailable())
		{
			$componentPage = 'mbx_list';
		}

		if ($componentPage === 'drafts' && !Feature::isInternalDraftsWebAvailable())
		{
			$componentPage = 'home';
		}

		$hasUserContext = is_object($USER) && $USER->isAuthorized() && (int)$USER->getId() > 0;
		$isScheduledMessageAvailable = $hasUserContext && Feature::isScheduledMessageAvailable();
		$isUndoSendAvailable = $hasUserContext && Feature::isUndoSendAvailable();
		$undoSendDelay = $isUndoSendAvailable
			? (new UndoSendPreference())->get((int)$USER->getId())
			: UndoSendPreference::DEFAULT_DELAY_SECONDS;
		$this->arResult['UNDO_SEND'] = [
			'available' => $isUndoSendAvailable,
			'delaySeconds' => $undoSendDelay,
			'showGuide' => $isUndoSendAvailable
				&& $undoSendDelay > 0
				&& Guide::shouldShowUndoSendGuide((int)$USER->getId()),
			'guideOptionName' => Guide::getUndoSendGuideOptionName(),
			'guideReady' => Guide::isUndoSendGuideReady((int)$USER->getId()),
		];
		if ($componentPage === 'scheduled' && !$isScheduledMessageAvailable)
		{
			$componentPage = 'home';
		}

		if ($componentPage === 'labels' && !LabelsFeature::isEnabled())
		{
			$componentPage = 'home';
		}

		if ($componentPage === 'vacation' && !Feature::isVacationAutoReplyAvailable())
		{
			$componentPage = 'home';
		}

		$gridPages = ['mbx_list', 'massconnect', 'config_permissions', 'sentrequests'];
		if (in_array($componentPage, $gridPages, true) && !Feature::isMailboxGridAvailable())
		{
			$componentPage = 'home';
		}

		if ($componentPage === 'mbx_list' && !LicenseManager::isMailboxManagementEnabled())
		{
			$this->arParams['MAIL_SLIDER_CODE'] = 'limit_v2_mail_mailboxes_management_grid';
			$this->includeComponentTemplate('hidden_module');

			return;
		}

		if ($componentPage === 'massconnect' && !LicenseManager::isMailboxesMassConnectEnabled())
		{
			$this->arParams['MAIL_SLIDER_CODE'] = 'limit_v2_mail_mailbox_massconnect';
			$this->includeComponentTemplate('hidden_module');

			return;
		}

		if ($componentPage === 'config_permissions' && !LicenseManager::isAccessRightsEnabled())
		{
			$this->arParams['MAIL_SLIDER_CODE'] = 'limit_v2_mail_access_rights';
			$this->includeComponentTemplate('hidden_module');

			return;
		}

		if ($componentPage === 'sentrequests' && !LicenseManager::isMailboxesMassConnectEnabled())
		{
			$this->arParams['MAIL_SLIDER_CODE'] = 'limit_v2_mail_mailbox_massconnect';
			$this->includeComponentTemplate('hidden_module');

			return;
		}

		$this->arResult['VARIABLES'] = $variables;

		$this->arResult['PATH_TO_USER_CALENDAR_EVENT'] = \CComponentEngine::makePathFromTemplate(
			$this->arParams['PATH_TO_USER_CALENDAR_EVENT'],
			array('user_id' => $USER->getId())
		);

		$this->arResult['PATH_TO_USER_IM_CHAT'] = \CComponentEngine::makePathFromTemplate(
			$this->arParams['PATH_TO_USER_IM_CHAT']
		);

		$this->arResult['PATH_TO_USER_TASKS_TASK'] = \CComponentEngine::makePathFromTemplate(
			$this->arParams['PATH_TO_USER_TASKS_TASK'],
			array('user_id' => $USER->getId())
		);

		$this->arResult['PATH_TO_USER_BLOG_POST'] = \CComponentEngine::makePathFromTemplate(
			$this->arParams['PATH_TO_USER_BLOG_POST'],
			array('user_id' => $USER->getId())
		);

		$this->arResult['PATH_TO_USER_BLOG_POST_EDIT'] = \CComponentEngine::makePathFromTemplate(
			$this->arParams['PATH_TO_USER_BLOG_POST_EDIT'],
			array('user_id' => $USER->getId())
		);
		$this->arResult['LEFT_PANEL_RESIZABLE'] = [
			'INITIAL_WIDTH' => 260,
			'MIN_WIDTH' => 240,
			'MAX_WIDTH' => 480,
			// Reserve the 14px handle in addition to the content minimum.
			'MIN_CONTENT_WIDTH' => 814,
			'KEYBOARD_STEP' => 10,
			'STORAGE' => [
				'TYPE' => 'localStorage',
				'KEY' => 'bx-mail-message-list-left-panel-width-' . (int)$USER->getId(),
				'VERSION' => 1,
			],
		];

		$APPLICATION->setAdditionalCSS('/bitrix/components/bitrix/mail.client.config/templates/.default/style.css');
		$APPLICATION->setAdditionalCSS('/bitrix/components/bitrix/mail.contact.avatar/templates/.default/style.css');

		$APPLICATION->setAdditionalCSS('/bitrix/components/bitrix/main.interface.buttons/templates/.default/style.css');

		$requestSource = $_REQUEST['source'] ?? null;
		if ($validSource = AnalyticsHelper::getValidatedSource($componentPage, $requestSource))
		{
			$this->arResult['ANALYTICS']['SOURCE'] = $validSource;
		}

		$templatePage = $componentPage;
		if (in_array($componentPage, ['drafts', 'scheduled'], true))
		{
			$this->arResult['VARIABLES']['list_mode'] = $componentPage;
			$templatePage = 'msg_list';
		}

		// The two screens that draw a list of messages load the extension of the old grid themselves, where
		// they build it. The rest never build a grid, but lean on what came along with it.
		if (!in_array($templatePage, ['home', 'msg_list'], true))
		{
			Main\UI\Extension::load('mail.messagegrid');
		}

		echo '<script>BX.message({MAIL_READ_REDESIGN_ENABLED: '
			. (Feature::isReadRedesignAvailable() ? 'true' : 'false')
			. '});</script>';

		// The rule of the reading form rides the intranet bindings on every page of the portal; this load keeps it
		// on a portal without intranet. Loaded after the intranet rules it would stand behind them, harmlessly.
		if (Feature::isReadRedesignAvailable())
		{
			Main\UI\Extension::load('mail.sidepanel-bindings');
		}

		$this->includeComponentTemplate($templatePage);
	}

}
