<?php
if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

use Bitrix\Landing\Copilot;
use Bitrix\Landing\Copilot\Services\CreateAiSiteChecker;
use Bitrix\Landing\AI\SiteBuilder\Tailwind\TailwindRuntimeEligibilityService;
use Bitrix\Landing\Folder;
use Bitrix\Landing\Integration\AiAssistant\Contract\AiSiteChatBindingContract;
use Bitrix\Landing\Integration\AiAssistant\Service\AiPromptHandoffService;
use Bitrix\Landing\Integration\AiAssistant\Service\AiSiteEditOrigin;
use Bitrix\Landing\Integration\AiAssistant\Service\AiSiteBindingService;
use Bitrix\Landing\Integration\AiAssistant\Service\AiSiteChatAvailabilityService;
use Bitrix\Landing\Integration\AiAssistant\Service\AiSiteChatContextService;
use Bitrix\Landing\Integration\AiAssistant\WidgetDataProvider;
use Bitrix\Landing\Manager;
use Bitrix\Landing\Internals\SiteTable;
use Bitrix\Landing\Markup\Editor\RetouchEditor;
use Bitrix\Landing\Markup\Intake;
use Bitrix\Landing\Markup\Manifest;
use Bitrix\Landing\Markup\MarkupPage;
use Bitrix\Landing\Site;
use Bitrix\Landing\Block;
use Bitrix\Landing\Landing;
use Bitrix\Landing\Site\Type;
use Bitrix\Landing\Syspage;
use Bitrix\Landing\Hook;
use Bitrix\Landing\Rights;
use Bitrix\Landing\Subtype\CustomCode;
use Bitrix\Landing\TemplateRef;
use Bitrix\Landing\Source\Selector;
use Bitrix\Landing\PublicAction\Demos;
use Bitrix\Landing\Metrika;
use Bitrix\Landing\Vibe\Vibe;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Event;
use Bitrix\Main\EventManager;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\ModuleManager;
use Bitrix\Intranet;
use Bitrix\Main\UI\Extension;
use Bitrix\Main\Web\Json;
use Bitrix\Main\Web\Uri;

Loc::loadMessages(__FILE__);

\CBitrixComponent::includeComponentClass('bitrix:landing.base');

class LandingViewComponent extends LandingBaseComponent
{
	private const PHONE_VERIFY_ENTITY_FORM = 'crm_webform';

	/**
	 * Elements of the auto publication switching event.
	 */
	private const METRIKA_ELEMENT_AUTO_PUBLICATION_ON = 'on';
	private const METRIKA_ELEMENT_AUTO_PUBLICATION_OFF = 'off';
	// the preview document reloaded with this parameter set to N shows the page without the retouch editor
	private const MARKUP_EDITOR_PARAM = 'markup_editor';
	private const MARKUP_AI_TURN_TIMEOUT_OPTION = 'markup_editor_ai_turn_timeout';
	private const MARKUP_AI_TURN_DEFAULT_TIMEOUT_MINUTES = 65;
	private const MARKUP_AI_TURN_ANSWER_ACTION = 'landing.markupeditor.getAnswerStatus';

	/**
	 * Total this type sites count.
	 * @deprecated since 19.0.0
	 * @var int
	 */
	protected $sitesCount;

	/**
	 * Total pages count in current site.
	 * @deprecated since 19.0.0
	 * @var int
	 */
	protected $pagesCount;

	/**
	 * Custom page flags by landing id, computed once per hit.
	 * @var array<int, bool>
	 */
	private array $markupPageFlags = [];

	/**
	 * Retouch editor options by landing id, computed once per hit.
	 * @var array<int, array{entry: string, landingId: int}|false>
	 */
	private array $markupEditorOptions = [];

	/**
	 * Carrier blocks of the retouch editor by landing id, read once per hit; null for a page without one.
	 * @var array<int, Block|null>
	 */
	private array $markupEditorBlocks = [];

	/**
	 * Returns Landing preview url for device.
	 * @param int $id Landing id.
	 * @return string|null
	 */
	protected function getDevicePreview(int $id): ?string
	{
		\Bitrix\Landing\Landing::setPreviewMode(true);

		$url = null;
		$landing = Landing::createInstance($id, [
			'skip_blocks' => true
		]);

		if ($landing->exist())
		{
			if (
				$landing->getSmnSiteId() &&
				Manager::isExtendedSMN() &&
				$this->arParams['DRAFT_MODE'] != 'Y'
			)
			{
				Manager::forceB24disable(true);
			}

			$url = $landing->getPublicUrl(false, true, $this->arParams['DRAFT_MODE'] !== 'Y');

			// Mark the device-preview URL with the editor-context flag (MARKER-01). Its value is
			// the parent portal origin, which the injected preview responder uses to validate
			// incoming postMessage commands. Built via Uri, never string concatenation.
			$parentOrigin = (Manager::isHttps() ? 'https://' : 'http://')
				. mb_strtolower(\Bitrix\Main\Context::getCurrent()->getServer()->getHttpHost());
			$previewUri = new Uri($url);
			$previewUri->addParams(['landing_device_preview' => $parentOrigin]);
			$url = $previewUri->getUri();
		}

		\Bitrix\Landing\Landing::setPreviewMode(false);

		return $url;
	}

	/**
	 * Just redirect to the landing preview page.
	 * @param int $id Landing id.
	 * @return boolean
	 */
	protected function actionPreview($id)
	{
		\Bitrix\Landing\Landing::setPreviewMode(true);

		$landing = Landing::createInstance($id, [
			'skip_blocks' => true
		]);
		if ($landing->exist())
		{
			if (
				$landing->getSmnSiteId() &&
				Manager::isExtendedSMN() &&
				$this->arParams['DRAFT_MODE'] != 'Y'
			)
			{
				Manager::forceB24disable(true);
			}
			$url = $landing->getPublicUrl(false, true, true);
			if ($this->arParams['DONT_LEAVE_AFTER_PUBLICATION'] == 'Y')
			{
				$uriPreview = new Uri($url);
				$uriPreview->addParams([
					'IFRAME' => 'Y'
				]);
				$url = $uriPreview->getUri();
			}
			\localRedirect($this->getTimestampUrl($url), true);
		}

		\Bitrix\Landing\Landing::setPreviewMode(false);

		$this->setErrors(
			$landing->getError()->getErrors()
		);

		return false;
	}

	/**
	 * Set auto publication flag to user option.
	 * @param string $check Auto publication flag (Y / N).
	 * @return void
	 */
	protected function actionChangeAutoPublication(string $check): void
	{
		$isEnabled = $check === 'Y';
		\CUserOptions::setOption('landing', 'auto_publication', $isEnabled ? 'Y' : 'N');

		$metrika = new Metrika\Metrika(
			Metrika\Categories::getBySiteType($this->arParams['TYPE']),
			Metrika\Events::autopub,
			Metrika\Tools::getBySiteType($this->arParams['TYPE']),
		);
		$metrika
			->setElement(
				$isEnabled
					? self::METRIKA_ELEMENT_AUTO_PUBLICATION_ON
					: self::METRIKA_ELEMENT_AUTO_PUBLICATION_OFF
			)
			->send()
		;
	}

	/**
	 * User try change top panel and need new data.
	 * @param int $lid Landing id.
	 * @return array
	 */
	protected function actionChangeTop($lid)
	{
		$site = null;
		$landing = Landing::createInstance($lid, [
			'skip_blocks' => true
		]);
		if ($landing->exist())
		{
			$site = $this->getSites([
				'filter' => [
					'ID' => $landing->getSiteId()
				]
			]);
		}
		if (!$landing->exist() || !$site)
		{
			return [
				'type' => 'error',
				'error_description' => 'Page not found'
			];
		}
		$site = array_pop($site);
		$rights = Rights::getOperationsForSite(
			$landing->getSiteId()
		);
		return $this->getTopPanelConfig($landing, $site, $rights);
	}

	/**
	 * Gets config for top panel.
	 * @param Landing $landing Landing instance.
	 * @param array $site Site landing's array.
	 * @param array $rights Rights landing's array.
	 * @return array
	 */
	protected function getTopPanelConfig(Landing $landing, array $site, array $rights)
	{
		$uiInstalled = Loader::includeModule('ui');
		return [
			'type' => $this->arParams['TYPE'],
			'id' => $landing->getId(),
			'url' => str_replace(' ', '%20', $this->arResult['~LANDING_FULL_URL'] ?? $landing->getPublicUrl()),
			'siteId' => $landing->getSiteId(),
			'siteTitle' => $site['TITLE'],
			'active' => $landing->isActive(),
			'draftMode' => $this->arParams['DRAFT_MODE'] == 'Y',
			'title' => $landing->getTitle(),
			'specialType' => $this->arResult['SPECIAL_TYPE'],
			'autoPublicationEnabled' =>
				$this->arResult['SPECIAL_TYPE'] === Site\Type::PSEUDO_SCOPE_CODE_FORMS ||
				\CUserOptions::getOption('landing', 'auto_publication', 'Y') === 'Y',
			'pagesCount' => $this->getPagesCount(
				$landing->getSiteId()
			),
			'storeEnabled' => (
				$this->arParams['TYPE'] == 'STORE' ||
				!Manager::isB24() &&
				Manager::isStoreEnabled()
			),
			'fullPublication' => $this->arParams['FULL_PUBLICATION'] == 'Y',
			'urls' => $this->getUrls(
				$landing
			),
			'sliderConditions' => $this->getSliderConditions(),
			'sliderFullConditions' => $this->getSliderFullConditions(),
			'rights' => [
				'settings' => in_array(
					Rights::ACCESS_TYPES['sett'],
					$rights
				),
				'public' => in_array(
					Rights::ACCESS_TYPES['public'],
					$rights
				) && $this->arResult['FAKE_PUBLICATION']
			],
			'helperFrameOpenUrl' => !$uiInstalled ? null : (string)(new Uri(\Bitrix\UI\Util::getHelpdeskUrl(true) . '/widget2/'))->addParams([
				'url' => (Manager::isHttps() ? 'https://' : 'http://') .
					Manager::getHttpHost() .
					Manager::getApplication()->getCurPageParam()
				,
				'user_id' => Manager::getUserId(),
				'is_cloud' => ModuleManager::isModuleInstalled('bitrix24') ? '1' : '0',
				'action' => 'open'
			]),
			'helpCodes' => [
				'form_general' => \Bitrix\Landing\Help::getHelpData('FORM_GENERAL', 'ru'),
				'widget_general' => \Bitrix\Landing\Help::getHelpData('WIDGET_GENERAL', 'ru')
			],
			'feedback' => [
				'forms' => (new Bitrix\UI\Form\FormProvider)->getPartnerFormList(),
				'portalUri' => (new Bitrix\UI\Form\UrlProvider)->getPartnerPortalUrl()
			],
		];
	}

	/**
	 * In some times we need show popup about site is now creating.
	 * @param int $siteId Site id.
	 * @return boolean
	 */
	protected function isNeedFirstPreparePopup($siteId)
	{
		if (!Manager::isB24())
		{
			return false;
		}
		$date = new \Bitrix\Main\Type\DateTime;
		$res = Site::getList(array(
			'filter' => array(
				'ID' => $siteId,
				'>DOMAIN.DATE_MODIFY' => $date->add('-15 seconds')
			)
		));
		if ($row = $res->fetch())
		{
			return true;
		}
		return false;
	}

	/**
	 * Publication landing.
	 * @param int $id Landing id.
	 * @param bool $disabledRedirect Disable redirect after publication.
	 * @return boolean
	 */
	protected function actionPublication($id, $disabledRedirect = false)
	{
		static $publicIds = [];

		if (isset($publicIds[$id]))
		{
			return $publicIds[$id];
		}

		$landing = Landing::createInstance($id, [
			'skip_blocks' => true
		]);
		$context = \Bitrix\Main\Application::getInstance()->getContext();
		$request = $context->getRequest();
		$agreementExist = isset($this->arParams['AGREEMENT']) &&
						  !empty($this->arParams['AGREEMENT']);

		// agreement already display
		if (
			$agreementExist &&
			$request->get('agreement') == 'Y'
		)
		{
			$publicIds[$id] = false;
			return $publicIds[$id];
		}

		if ($landing->exist())
		{
			// display agreement
			$uriSave = new Uri(
				$request->getRequestUri()
			);
			$uriSave->deleteParams(array(
				'agreement'
			));
			if (
				isset($this->arParams['AGREEMENT']) &&
				!empty($this->arParams['AGREEMENT'])
			)
			{
				$uriSave->addParams(array(
					'agreement' => 'Y'
				));
				\localRedirect($uriSave->getUri(), true);
			}
			$metrikaParams = new Metrika\FieldsDto(
				subSection: 'from_editor',
				element: 'manual',
			);
			if (SiteTable::withDeferredDomainActivation(function () use ($landing, &$publicIds, $metrikaParams) {
				return $this->publishPageAndAreas($landing, $publicIds, $metrikaParams);
			}))
			{
				if ($disabledRedirect)
				{
					return $publicIds[$id];
				}
				if ($this->isNeedFirstPreparePopup($landing->getSiteId()))
				{
					$this->addError(
						'SITE_IS_NOW_CREATING'
					);
					return false;
				}
				else if ($this->arParams['DONT_LEAVE_AFTER_PUBLICATION'] != 'Y')
				{
					$url = $landing->getPublicUrl(false, true, true);
					\localRedirect($this->getTimestampUrl($url), true);
				}
				else
				{
					$this->arResult['CUR_URI'] = $this->getUri(
						['success' => 'Y']
					);
					return true;
				}
			}
			return false;
		}

		$this->setErrors(
			$landing->getError()->getErrors()
		);

		$publicIds[$id] = false;
		return $publicIds[$id];
	}

	private function publishPageAndAreas(Landing $landing, array &$publicIds, Metrika\FieldsDto $metrikaParams): bool
	{
		if (!$landing->publication(null, $metrikaParams))
		{
			$this->setErrors($landing->getError()->getErrors());
			return false;
		}

		$id = $landing->getId();
		$publicIds[$id] = true;
		// current landing is not area
		$areas = $landing->getAreas();
		if (!in_array($id, $areas))
		{
			foreach ($areas as $aId)
			{
				if (isset($publicIds[$aId]))
				{
					continue;
				}
				$landingArea = Landing::createInstance($aId, [
					'skip_blocks' => true
				]);
				$meta = $landingArea->getMeta();
				if ($meta['ACTIVE'] != 'Y')
				{
					$meta['PUBLIC'] = 'N';
				}
				if ($meta['PUBLIC'] == 'Y')
				{
					$publicIds[$aId] = true;
					continue;
				}
				if (
					$landingArea->exist() &&
					$landingArea->publication()
				)
				{
					$publicIds[$aId] = true;
				}
				else
				{
					$error = $landingArea->getError()->getFirstError();
					$this->addError(
						$error->getCode(),
						$error->getMessage()
					);
					return false;
				}
			}
		}

		return true;
	}

	/**
	 * Publication all landing in site of current landing.
	 * @param int $id Landing id.
	 * @return bool
	 */
	protected function actionPublicationGlobal(int $id): bool
	{
		return $this->actionPublicationAll($id);
	}

	/**
	 * Publication all landing in site of current landing.
	 * @param int $id Landing id.
	 * @return bool
	 */
	protected function actionPublicationAll(int $id): bool
	{
		$landing = Landing::createInstance($id, [
			'skip_blocks' => true
		]);

		if ($landing->exist())
		{
			$siteId = $landing->getSiteId();
			if (!SiteTable::withDeferredDomainActivation(fn () => $this->publishSitePages($siteId)))
			{
				return false;
			}

			if ($this->isNeedFirstPreparePopup($siteId))
			{
				$this->addError(
					'SITE_IS_NOW_CREATING'
				);
				return false;
			}
			if ($this->arParams['DONT_LEAVE_AFTER_PUBLICATION'] != 'Y')
			{
				$url = $landing->getPublicUrl(false, true, true);
				\localRedirect($this->getTimestampUrl($url), true);
			}
			else
			{
				$this->arResult['CUR_URI'] = $this->getUri(
					['success' => 'Y']
				);
				return true;
			}
		}

		$this->setErrors(
			$landing->getError()->getErrors()
		);

		return false;
	}

	private function publishSitePages(int $siteId): bool
	{
		$pages = $this->getLandings(array(
			'filter' => array(
				'SITE_ID' => $siteId,
				[
					'LOGIC' => 'OR',
					['FOLDER_ID' => null],
					['!FOLDER_ID' => Folder::getFolderIdsForSite($siteId, ['=DELETED' => 'Y']) ?: [-1]]
				]
			)
		));
		foreach ($pages as $page)
		{
			if ($page['ACTIVE'] != 'Y')
			{
				$page['PUBLIC'] = 'N';
			}
			if ($page['PUBLIC'] == 'Y')
			{
				continue;
			}
			if (!$this->actionPublication($page['ID'], true))
			{
				return false;
			}
		}

		$inactiveSite = Site::getList([
			'select' => ['ID'],
			'filter' => ['=ID' => $siteId, '=ACTIVE' => 'N'],
		])->fetch();
		if ($inactiveSite)
		{
			// Site publication can update folders before checking the site's publication right.
			if (Rights::isOn() && !Rights::hasAccessForSite($siteId, Rights::ACCESS_TYPES['public']))
			{
				$this->addError('LANDING_ERROR_ACCESS_DENIED');
				return false;
			}

			$metrikaParams = new Metrika\FieldsDto(
				subSection: 'from_editor',
				element: 'manual',
			);
			$result = Site::publication($siteId, true, $metrikaParams);
			if (!$result->isSuccess())
			{
				$this->setErrors($result->getErrors());
				return false;
			}
		}

		return true;
	}

	/**
	 * Cancel publication the landing.
	 * @param int $id Landing id.
	 * @return boolean
	 */
	protected function actionUnpublic($id)
	{
		$landing = Landing::createInstance($id, [
			'skip_blocks' => true
		]);

		if ($landing->exist())
		{
			if ($landing->unpublic())
			{
				return true;
			}
		}

		$this->setErrors(
			$landing->getError()->getErrors()
		);

		return false;
	}

	/**
	 * Gets sites count.
	 * @return int
	 */
	public function getSitesCount()
	{
		static $sitesCount = null;

		if (is_int($sitesCount))
		{
			return $sitesCount;
		}

		$filter = [
			'=TYPE' => $this->arParams['TYPE']
		];
		// in group mode exist only one site == current
		if ($this->arParams['TYPE'] == 'GROUP')
		{
			$filter['ID'] = $this->arParams['SITE_ID'];
		}

		$res = Site::getList(array(
			'select' => array(
				new \Bitrix\Main\Entity\ExpressionField(
					'CNT', 'COUNT(*)'
				)
			),
			'filter' => $filter
		));
		if ($row = $res->fetch())
		{
			$sitesCount = $row['CNT'];
		}
		else
		{
			$sitesCount = 0;
		}

		return $sitesCount;
	}

	/**
	 * Gets pages count of current site.
	 * @param int $siteId Site id.
	 * @return int
	 */
	public function getPagesCount($siteId = null)
	{
		static $sites = [];

		if ($siteId === null)
		{
			$siteId = $this->arParams['SITE_ID'];
		}

		if (isset($sites[$siteId]))
		{
			return $sites[$siteId];
		}

		$res = Landing::getList(array(
			'select' => array(
				new \Bitrix\Main\Entity\ExpressionField(
					'CNT', 'COUNT(*)'
				)
			),
			'filter' => array(
				'=SITE_ID' => $siteId
			)
		));
		if ($row = $res->fetch())
		{
			$sites[$siteId] = (int) $row['CNT'];
		}
		else
		{
			$sites[$siteId] = 0;
		}

		return $sites[$siteId];
	}

	/**
	 * Returns additional references for placeholders.
	 * @param int $siteId Site id.
	 * @return array
	 */
	protected function getReferences(int $siteId): array
	{
		$references = [];

		$crmContacts = \Bitrix\Landing\Connector\Crm::getContacts(
			$siteId
		);
		if (!empty($crmContacts['PHONE']))
		{
			$references[] = [
				'value' => 1,
				'text' => $crmContacts['PHONE']
			];
		}

		return $references;
	}

	/**
	 * Returns block section, opened by default.
	 * @param string $type Site type.
	 * @return string
	 */
	protected function getCurrentBlockSection(string $type): string
	{
		$storeKey = 'opened_types';
		$openedTypes = (array)$this->getUserOption($storeKey);
		if (!in_array($type, $openedTypes))
		{
			$openedTypes[] = $type;
			$this->setUserOption($storeKey, $openedTypes);
			switch ($type)
			{
				case 'PAGE':
				case 'STORE':
					return 'cover';
				case 'KNOWLEDGE':
					return 'recommended';
			}
		}

		return 'last';
	}

	protected function getCrmFormEditorData(int $formId): ?array
	{
		static $formEditorData = null;
		if (!is_array($formEditorData))
		{
			$formEditorData = \Bitrix\Landing\PublicAction\Form::getEditorData($formId)->getResult();
		}
		return $formEditorData;
	}

	/**
	 * Handler on view landing.
	 * @return void
	 */
	protected function onLandingView()
	{
		$type = mb_strtoupper($this->arParams['TYPE']);
		$landing = $this->arResult['LANDING'];
		$site = $this->arResult['SITE'];
		$params = $this->arParams;
		$arResult = $this->arResult;
		$eventManager = EventManager::getInstance();
		$eventManager->addEventHandler('landing', 'onLandingView',
			function(Event $event) use ($type, $params, $arResult, $landing, $site)
			{
				/** @var \Bitrix\Landing\Landing $landing */
				$result = new \Bitrix\Main\Entity\EventResult;
				$b24 = \Bitrix\Landing\Manager::isB24();
				$isStore = \Bitrix\Landing\Manager::isStoreEnabled();
				$options = $event->getParameter('options');
				$meta = $landing->getMeta();
				$options['url'] = $arResult['~LANDING_FULL_URL'] ?? $landing->getPublicUrl();
				$options['allow_svg'] = Manager::getOption('allow_svg_content') === 'Y';
				$options['ai_text_available'] = $arResult['AI_TEXT_AVAILABLE'];
				$options['copilot_available'] = $arResult['COPILOT_AVAILABLE'];
				$options['copilot_name'] = Copilot\Services\NameService::getCopilotName();
				$options['editor_ai_action_title'] = Copilot\Services\NameService::replaceCopilotName(
					Loc::getMessage('LANDING_TITLE_OF_EDITOR_ACTION_BITRIX_GPT')
				);
				$options['ai_text_active'] = $arResult['AI_TEXT_ACTIVE'];
				$options['ai_image_available'] = $arResult['AI_IMAGE_AVAILABLE'];
				$options['ai_image_active'] = $arResult['AI_IMAGE_ACTIVE'];
				$options['ai_unactive_info_code'] = $arResult['AI_UNACTIVE_INFO_CODE'];
				$options['google_images_available'] = Manager::isB24();
				$options['vkVideoAvailable'] = Manager::availableOnlyForZone('ru');
				$options['allow_minisites'] = \Bitrix\Landing\Restriction\Form::isMinisitesAllowed();
				$isAiSiteCreated = (new CreateAiSiteChecker())->isSiteCreated($landing->getSiteId());
				$options['folder_id'] = $landing->getFolderId();
				$options['version'] = Manager::getVersion();
				$options['default_section'] = $this->getCurrentBlockSection($type);
				$options['blockControlsEnabled'] = !Copilot\Manager::isAiSitesEnabled() || !$isAiSiteCreated;
				$options['markupPage'] = $this->isMarkupPageLanding((int)$landing->getId());
				$options['markupEditor'] = $this->getMarkupEditorOption((int)$landing->getId());
				// the selected element change is a legacy tool: a legacy page of the selected legacy generation only,
				// and only while the editor chat itself is available to the user
				$options['aiSiteSelectedElementEditEnabled'] =
					$isAiSiteCreated
					&& !$options['markupPage']
					&& Copilot\Manager::isAiSitesLegacyEnabled()
					&& $this->isAiSiteProductAvailable()
				;
				$options['tailwindRuntimeEnabled'] = (new TailwindRuntimeEligibilityService())->isLandingSupported((int)$landing->getId());
				$options['specialType'] = $this->arResult['SPECIAL_TYPE'];
				$options['autoPublicationEnabled'] =
					$this->arResult['SPECIAL_TYPE'] === Type::PSEUDO_SCOPE_CODE_FORMS ||
					\CUserOptions::getOption('landing', 'auto_publication', 'Y') === 'Y'
				;
				if (
					$options['specialType'] === Type::PSEUDO_SCOPE_CODE_FORMS
					&& Loader::includeModule('crm')
				)
				{
					$formId = $this->getFormIdByLandingId($landing->getId());
					$options['formEditorData'] = $formId ? $this->getCrmFormEditorData($formId) : [];
				}
				$options['tplCode'] = $meta['TPL_CODE'] ?: null;
				$options['params'] = (array)$params['PARAMS'];
				$options['params']['type'] = $params['TYPE'];
				$options['params']['draftMode'] = $params['DRAFT_MODE'] == 'Y';
				$options['params']['sef_url']['design_block'] = $arResult['TOP_PANEL_CONFIG']['urls']['designBlock'];
				if ($options['params']['draftMode'])
				{
					$options['params']['editor'] = [
						'externalUrlTarget' => '_blank'
					];
				}
				if (!$site['TPL_CODE'] && mb_strpos($site['XML_ID'], '|'))
				{
					[, $site['TPL_CODE']] = explode('|', $site['XML_ID']);
				}
				$options['sites_count'] = $this->getSitesCount();
				$options['pages_count'] = $this->getPagesCount($landing->getSiteId());
				$options['references'] = $this->getReferences($landing->getSiteId());
				$options['syspages'] = array();
				$options['helps'] = [
					'DYNAMIC_BLOCKS' => \Bitrix\Landing\Help::getHelpUrl('DYNAMIC_BLOCKS')
				];
				// features
				$options['features'] = [];
				if (($type === 'KNOWLEDGE' || $type === 'GROUP'))
				{
					$options['features'][] = 'diskFile';
				}
				// rights
				$options['rights'] = Rights::getOperationsForSite(
					$landing->getSiteId()
				);
				// placements
				$options['placements'] = array(
					'blocks' => array(),
					'image' => array()
				);
				$options['hooks'] = array(
					'YACOUNTER' => array(),
					'GACOUNTER' => array(),
					'B24BUTTON' => array()
				);
				if (!Manager::isB24())
				{
					unset($options['hooks']['B24BUTTON']);
				}
				$options['lastModified'] = isset($meta['DATE_MODIFY'])
					? $meta['DATE_MODIFY']->getTimestamp()
					: null;
				$options['sources'] = array_values(Selector::getSources([]));
				// gets default pages in this site
				// @todo: should refactor for several types (detail, ...)
				if ($options['sources'])
				{
					foreach ($options['sources'] as &$source)
					{
						$source['default'] = [
							'detail' => ''
						];
						$checkPages = [
							'detail' => []
						];
						// get available templates
						$demoPages = Demos::getPageList(
							'page',
							['section' => 'dynamic:' . $source['id']]
						)->getResult();
						foreach ($demoPages as $demoItem)
						{
							if (in_array('dynamic:detail', $demoItem['SECTION']))
							{
								$checkPages['detail'][] = $demoItem['ID'];
							}
						}
						if ($checkPages['detail'])
						{
							$res = Landing::getList([
								'select' => [
									'ID', 'TPL_CODE'
								],
								'filter' => [
									'SITE_ID' => $this->arParams['SITE_ID']
								],
								'order' => [
									'ID' => 'asc'
								]
							]);
							while ($row = $res->fetch())
							{
								if (in_array($row['TPL_CODE'], $checkPages['detail']))
								{
									$source['default']['detail'] = '#landing' . $row['ID'];
								}
							}
						}
					}
					unset($source);
				}
				// product type
				if (ModuleManager::isModuleInstalled('bitrix24'))
				{
					$options['productType'] = 'b24cloud';
				}
				else if (ModuleManager::isModuleInstalled('intranet'))
				{
					$options['productType'] = 'b24selfhosted';
				}
				else
				{
					$options['productType'] = 'smn';
				}
				// some hooks
				$hookSite = Hook::getForSite($params['SITE_ID']);
				$hookLanding = Hook::getForLanding($params['LANDING_ID']);
				foreach ($options['hooks'] as $hook => &$hookFields)
				{
					$fields = array();
					if (
						isset($hookLanding[$hook]) &&
						$hookLanding[$hook]->enabled()
					)
					{
						$fields = $hookLanding[$hook]->getFields();
					}
					elseif (
						isset($hookSite[$hook]) &&
						$hookSite[$hook]->enabled()
					)
					{
						$fields = $hookSite[$hook]->getFields();
					}
					foreach ($fields as $fieldCode => $field)
					{
						$hookFields[$fieldCode] = $field->getValue();
					}
				}
				unset($hookFields);
				// resolve button24's id
				if (isset($options['hooks']['B24BUTTON']['CODE']) && $options['hooks']['B24BUTTON']['CODE'] !== 'N')
				{
					foreach (Hook\Page\B24button::getButtonsData() as $button)
					{
						if (strpos($button['SCRIPT'], $options['hooks']['B24BUTTON']['CODE']) !== false)
						{
							$options['hooks']['B24BUTTON']['ID'] = $button['ID'];
							break;
						}
					}
				}
				// get system pages
				foreach (Syspage::get($landing->getSiteId()) as $code => $page)
				{
					$options['syspages'][$code] = array(
						'landing_id' => $page['LANDING_ID'],
						'name' => $page['TITLE']
					);
				}
				if ($indexPageId = $this->arResult['SITE']['LANDING_ID_INDEX'])
				{
					$res = Landing::getList([
						'select' => [
							'TITLE'
						],
						'filter' => [
							'ID' => $indexPageId,
							'CHECK_PERMISSIONS' => 'N'
						]
				 	]);
					if ($row = $res->fetch())
					{
						$options['syspages']['mainpage'] = array(
							'landing_id' => $indexPageId,
							'name' => $row['TITLE']
						);
					}
				}
				// special check for type = SMN
				if ($options['params']['type'] == 'SMN')
				{
					if (isset($options['syspages']['catalog']))
					{
						$options['params']['type'] = 'STORE';
					}
				}
				if (Loader::includeModule('bitrix24'))
				{
					$options['license'] = \CBitrix24::getLicenseType();
				}
				// redefine options
				if (Loader::includeModule('rest'))
				{
					// add placements
					$res = \Bitrix\Rest\PlacementTable::getList(array(
						'select' => array(
							'ID', 'APP_ID', 'PLACEMENT', 'TITLE',
							'APP_NAME' => 'REST_APP.APP_NAME'
						),
						'filter' => array(
							array(
								'LOGIC' => 'OR',
								['PLACEMENT' => 'LANDING_BLOCK_%'],
								['=PLACEMENT' => 'LANDING_IMAGE']
							)
						),
						'order' => array(
							'ID' => 'DESC'
						)
					));
					while ($row = $res->fetch())
					{
						$placementType = ($row['PLACEMENT'] == 'LANDING_IMAGE')
										? 'image'
										: 'blocks';
						$row['PLACEMENT'] = mb_strtolower(mb_substr($row['PLACEMENT'], 14));
						if (!isset($options['placements'][$placementType][$row['PLACEMENT']]))
						{
							$options['placements'][$placementType][$row['PLACEMENT']] = array();
						}
						$options['placements'][$placementType][$row['PLACEMENT']][$row['ID']] = array(
							'id' => $row['ID'],
							'placement' => $row['PLACEMENT'],
							'app_id' => $row['APP_ID'],
							'title' => trim($row['TITLE'])
										? $row['TITLE']
										: $row['APP_NAME']
						);
					}
				}
				$result->modifyFields(array(
					'options' => $options
				));
				return $result;
			}
		);
	}

	/**
	 * Handler on template epilog.
	 * @return void
	 */
	protected function onEpilog()
	{
		$eventManager = EventManager::getInstance();
		$eventManager->addEventHandler('main', 'OnEpilog',
			function()
			{
				Manager::initAssets($this->arParams['LANDING_ID']);
			}
		);
	}

	/**
	 * Gets get some system urls for template.
	 * @param Landing $landing Landing instance.
	 * @param array $site Site row.
	 * @return Uri[]
	 */
	protected function getUrls(Landing $landing, $site = null)
	{
		if ($site === null)
		{
			$site = $this->getSites([
				'filter' => [
					'ID' => $landing->getSiteId()
				]
			]);
			$site = array_shift($site);
		}

		$replaceParamUrl = function($sefCode) use($landing)
		{
			static $sefUrls = null;
			if ($sefUrls === null)
			{
				$sefUrls = isset($this->arParams['SEF'])
					? $this->arParams['SEF']
					: (
					isset($this->arParams['PARAMS']['sef_url'])
						? $this->arParams['PARAMS']['sef_url']
						: ''
					);
			}
			if (!isset($sefUrls[$sefCode]))
			{
				return '';
			}
			$urlReplace = [
				'#site_show#' => $landing->getSiteId(),
				'#site_edit#' => $landing->getSiteId(),
				'#landing_edit#' => $landing->getId()
			];
			return str_replace(
				array_keys($urlReplace),
				array_values($urlReplace),
				$sefUrls[$sefCode]
			);
		};

		$urls = [];
		$curUrl = $replaceParamUrl('landing_view');
		$sessId = bitrix_sessid();
		$urlsConfig = [
			'publication' => [
				'param' => $landing->getId(),
				'code' => $landing->getXmlId(),
				'site_code' => $site['XML_ID'],
				'sessid' => $sessId
			],
			'publicationAll' => [
				'param' => $landing->getId(),
				'site_id' => $landing->getSiteId(),
				'code' => $landing->getXmlId(),
				'site_code' => $site['XML_ID'],
				'sessid' => $sessId
			],
			'publicationGlobal' => [
				'param' => $landing->getId(),
				'site_id' => $landing->getSiteId(),
				'code' => $landing->getXmlId(),
				'site_code' => $site['XML_ID']
			],
			'preview' => [
				'landing_mode' => 'preview',
				'param' => $landing->getId(),
				'code' => $landing->getXmlId(),
				'site_code' => $site['XML_ID'],
				'sessid' => $sessId
			]
		];
		foreach ($urlsConfig as $code => $config)
		{
			$config['action'] = $code;
			$uri = new Uri($curUrl);
			$uri->addParams($config);
			$urls[$code] = $uri;
		}

		$urls['preview_device'] = new Uri(
			$this->getDevicePreview($landing->getId())
		);
		$urls['landings'] = new Uri(
			$replaceParamUrl('site_show')
		);
		$urls['landingView'] = new Uri(
			$replaceParamUrl('landing_view')
		);
		$urls['designBlock'] = new Uri(
			str_replace('#', '__', $this->arParams['PARAMS']['sef_url']['landing_view'] ?? '')
		);
		$urls['designBlock']->addParams([
			'design_block' => '__block_id__'
		]);
		$urls['landingEdit'] = new Uri(
			$replaceParamUrl('landing_edit')
		);
		$urls['landingDesign'] = new Uri(
			$replaceParamUrl('landing_design')
		);
		$urls['landingSiteEdit'] = new Uri(
			$replaceParamUrl('site_edit')
		);
		$urls['landingSiteDesign'] = new Uri(
			$replaceParamUrl('site_design')
		);
		$urls['landingCatalogEdit'] = new Uri(
			$replaceParamUrl('site_edit')
		);
		$urls['landingCatalogEdit']->addParams([
			'tpl' => 'catalog'
		]);
		$urls['landingFrame'] = new Uri(
			$replaceParamUrl('landing_view')
		);
		$urls['landingFrame']->addParams([
			'landing_mode' => 'edit'
		]);
		if ($this->arParams['DONT_LEAVE_AFTER_PUBLICATION'] == 'Y')
		{
			$urls['landingFrame']->addParams([
				'IFRAME' => 'Y'
			]);
		}
		if (isset($_GET['newLanding']) && $_GET['newLanding'] === 'Y')
		{
			$urls['landingFrame']->addParams([
				'newLanding' => 'Y'
			]);
		}
		// the editor frame is loaded by its own request: the analytics mark of the transition
		// from the AI generation lives on the outer address and reaches the frame only here
		if (
			$this->request(Metrika\EditorOpenEventResolver::FROM_GENERATOR_PARAM)
			=== Metrika\EditorOpenEventResolver::FROM_GENERATOR_PARAM_VALUE
		)
		{
			$urls['landingFrame']->addParams([
				Metrika\EditorOpenEventResolver::FROM_GENERATOR_PARAM
					=> Metrika\EditorOpenEventResolver::FROM_GENERATOR_PARAM_VALUE
			]);
		}

		return $urls;
	}

	/**
	 * Gets conditions for slider init.
	 * @return array
	 */
	protected function getSliderConditions(): array
	{
		$sliderConditions = [];

		$sliderUrlKeys = [
			'landing_settings',
			'site_settings',
		];
		$sefUrls = isset($this->arParams['SEF'])
					? $this->arParams['SEF']
					: (
						isset($this->arParams['PARAMS']['sef_url'])
						? $this->arParams['PARAMS']['sef_url']
						: []
					);
		foreach ($sliderUrlKeys as $key)
		{
			if (isset($sefUrls[$key]) && $sefUrls[$key])
			{
				$url = $sefUrls[$key];
				$url = str_replace(
					['#site_show#', '#site_edit#', '#landing_edit#', '?'],
					['[0-9]+', '[0-9]+', '[0-9]+', '\\?'],
					$url
				);
				$sliderConditions[$key] = $url;
			}
		}

		if (isset($sliderConditions['site_show']))
		{
			$sliderConditions['site_show'] .= '(?!view)';
		}

		return array_values($sliderConditions);
	}

	/**
	 * Gets conditions for slider init, open in fullscreen
	 * @return array
	 */
	public function getSliderFullConditions(): array
	{
		$conditions = [
			$this->getUrlAddSidepanelCondition(false),
		];

		return $conditions;
	}

	private function isAiAssistantPanelSupportedSiteType(): bool
	{
		return in_array(
			$this->arParams['TYPE'],
			['PAGE', 'STORE'],
			true,
		);
	}

	private function prepareAiSiteEditorTriggerData(
		int $siteId,
		int $pageId,
		string $siteTitle,
		string $pageTitle,
		bool $isAiSiteCreated,
		bool $canEditSite,
		bool $isEditorShellContext,
	): void
	{
		$this->arResult['AI_SITE_BINDING_ID'] = 0;
		$this->arResult['AI_SITE_TRIGGER_ENTITY_ID'] = '';
		$this->arResult['AI_SITE_TRIGGER_CODE'] = AiSiteChatBindingContract::TRIGGER_CODE;
		$this->arResult['AI_SITE_TRIGGER_CONTEXT'] = [];
		$this->arResult['AI_SITE_TRIGGER_ENABLED'] = false;

		if (
			!$isAiSiteCreated
			|| !$canEditSite
			|| !$isEditorShellContext
			|| !($this->arResult['SHOW_AI_ASSISTANT_PANEL'] ?? false)
			|| !$this->isAiSiteProductAvailable()
			|| $siteId <= 0
			|| $pageId <= 0
		)
		{
			return;
		}

		// An AI page of the generation that is not selected keeps its editor, but gets no site AI:
		// the format is checked before the binding, so a mismatch leaves no binding row behind.
		$isMarkupPage = $this->isMarkupPageLanding($pageId);
		$pageModeAvailability = $this->getAiSiteChatAvailabilityService()
			->checkPageFormatModeAvailability($isMarkupPage)
		;
		if (!$pageModeAvailability->isAvailable())
		{
			return;
		}

		$userId = $this->getCurrentUserId();
		if ($userId <= 0)
		{
			return;
		}

		$bindings = $this->getAiSiteBindingService();
		$bindingId = $bindings->getOrCreateForSite($userId, $siteId);
		$this->arResult['AI_SITE_BINDING_ID'] = $bindingId;
		// The chat follows the work accepted on the binding, not the page and not the selected
		// generation; a binding of a site without such a work keeps the bare key.
		$this->arResult['AI_SITE_TRIGGER_ENTITY_ID'] = $bindings->isAgentBinding($bindingId, $userId)
			? $bindingId . ':editor'
			: $bindings->getAcceptedWorkChatEntityId($bindingId, $userId)
		;
		$this->arResult['AI_SITE_TRIGGER_CONTEXT'] = $this->getAiSiteChatContextService()->getEditorContext(
			$bindingId,
			$siteId,
			$pageId,
			$siteTitle,
			$pageTitle,
			isMarkupPage: $isMarkupPage,
		);
		$this->arResult['AI_SITE_TRIGGER_ENABLED'] =
			$bindingId > 0
			&& $this->isAiSiteTriggerIntegrationAvailable($bindingId)
		;
	}

	private function isAiSiteEditorShellContext(): bool
	{
		return $this->request('landing_mode') === ''
			&& $this->request('action') !== 'preview'
		;
	}

	private function isAiSiteTriggerIntegrationAvailable(int $bindingId): bool
	{
		$override = $this->getAiSiteTriggerIntegrationAvailableOverride();
		if ($override !== null)
		{
			return $override;
		}

		return $this->getAiSiteChatAvailabilityService()->isTriggerAvailable($bindingId);
	}

	protected function isAiSiteProductAvailable(): bool
	{
		return $this->getAiSiteChatAvailabilityService()
			->isAiSiteEditorChatProductAvailable()
		;
	}

	protected function getCurrentUserId(): int
	{
		return Manager::getUserId();
	}

	protected function isMarkupPageLanding(int $landingId): bool
	{
		return $this->markupPageFlags[$landingId] ??= MarkupPage::isMarkupLanding($landingId);
	}

	/**
	 * The retouch editor option of the page: the entry of the package and the id of the page when
	 * the page is a custom one, the retouch editor is available and the user may edit the page;
	 * false otherwise, so the editor keeps the frame of the custom page.
	 * @return array{entry: string, landingId: int}|false
	 */
	protected function getMarkupEditorOption(int $landingId): array|false
	{
		return $this->markupEditorOptions[$landingId] ??= $this->resolveMarkupEditorOption($landingId);
	}

	protected function isMarkupEditorAvailable(): bool
	{
		return RetouchEditor::isAvailable();
	}

	protected function canEditLanding(int $landingId): bool
	{
		return Rights::hasAccessForLanding($landingId, Rights::ACCESS_TYPES['edit']);
	}

	/**
	 * The editor extension reloads the preview document with markup_editor=N when it gave up the mount:
	 * that render keeps the frame of the custom page. The parameter lives in the address of the reload only.
	 */
	protected function isMarkupEditorDeclined(): bool
	{
		return $this->request(self::MARKUP_EDITOR_PARAM) === 'N';
	}

	/**
	 * The options of the turn controller of the retouch editor in the top window: the page, the deadline
	 * of one turn of the agent and the action that reports the answer; false when the page has no
	 * retouch editor.
	 * @return array{landingId: int, timeoutMs: int, answerAction: string}|false
	 */
	protected function getMarkupAiTurnOptions(int $landingId): array|false
	{
		if ($this->getMarkupEditorOption($landingId) === false)
		{
			return false;
		}

		return [
			'landingId' => $landingId,
			'timeoutMs' => $this->getMarkupAiTurnTimeoutMinutes() * 60 * 1000,
			'answerAction' => self::MARKUP_AI_TURN_ANSWER_ACTION,
		];
	}

	/**
	 * The deadline of one turn in minutes from the option of the module; a value that is not
	 * a positive whole number gives the default.
	 */
	protected function getMarkupAiTurnTimeoutMinutes(): int
	{
		$value = trim((string)Option::get('landing', self::MARKUP_AI_TURN_TIMEOUT_OPTION));
		if (preg_match('/^[0-9]+$/D', $value) !== 1 || (int)$value <= 0)
		{
			return self::MARKUP_AI_TURN_DEFAULT_TIMEOUT_MINUTES;
		}

		return (int)$value;
	}

	/**
	 * The script of the top window that creates the turn controller of the retouch editor before the chat
	 * panel is built; an empty string for a page without the retouch editor or without the expandable chat.
	 * The creation is guarded, so the script does nothing until the controller extension is loaded.
	 */
	public function getMarkupAiTurnScript(bool $isAiAssistantChatExpandable): string
	{
		$options = $this->arResult['MARKUP_AI_TURN'] ?? false;
		if (!$isAiAssistantChatExpandable || !is_array($options))
		{
			return '';
		}

		return 'if (BX.Landing.MarkupEditorAiTurn?.TurnController)' . "\n"
			. '{' . "\n"
			. "\t" . 'BX.Landing.MarkupEditorAiTurn.TurnController.create(' . Json::encode($options) . ');' . "\n"
			. '}' . "\n"
		;
	}

	/**
	 * Hands the carrier of the page to the retouch editor in the preview document: the extension of
	 * the editor is loaded and the carrier block is printed without the payload of its source, so the
	 * sandbox frame of landing.customcode is not mounted. A page without the option is left as is.
	 * @return bool Whether the page is shown in the retouch editor.
	 */
	public function prepareMarkupEditorView(): bool
	{
		$option = $this->arResult['MARKUP_EDITOR'] ?? false;
		if (!is_array($option))
		{
			return false;
		}

		$block = $this->findMarkupEditorBlock((int)$option['landingId']);
		if ($block === null)
		{
			return false;
		}

		Extension::load('landing.markup-editor');
		CustomCode::setExternalMount((int)$block->getId());

		return true;
	}

	/**
	 * @return array{entry: string, landingId: int}|false
	 */
	private function resolveMarkupEditorOption(int $landingId): array|false
	{
		if (
			$landingId <= 0
			|| $this->isMarkupEditorDeclined()
			|| !$this->isMarkupPageLanding($landingId)
			|| !$this->isMarkupEditorAvailable()
			|| !$this->canEditLanding($landingId)
		)
		{
			return false;
		}

		$entryPath = $this->getMarkupEntryPath($landingId);
		if ($entryPath === null)
		{
			return false;
		}

		return [
			'entry' => $entryPath,
			'landingId' => $landingId,
		];
	}

	/**
	 * The path of the entry of the stored package of the page. The draft of the page is read, as
	 * the editor shows it; null for a carrier whose manifest is not saved yet.
	 */
	private function getMarkupEntryPath(int $landingId): ?string
	{
		$block = $this->findMarkupEditorBlock($landingId);
		$manifest = $block ? Manifest::fromJson($block->getMarkupManifest()) : null;
		// a manifest of the first version has no reverse map of links: the adapter refuses it
		if ($manifest === null || $manifest->getVersion() < 2)
		{
			return null;
		}
		$entryPath = (string)($manifest->getEntry()['path'] ?? '');

		return $entryPath !== '' ? $entryPath : null;
	}

	/**
	 * The carrier block of the page as the editor works with it: the draft blocks, the way the edit mode
	 * of the landing loads them; null for a page without one.
	 */
	private function findMarkupEditorBlock(int $landingId): ?Block
	{
		if (array_key_exists($landingId, $this->markupEditorBlocks))
		{
			return $this->markupEditorBlocks[$landingId];
		}

		$landing = $this->arResult['LANDING'] ?? null;
		if (!$landing instanceof Landing || (int)$landing->getId() !== $landingId)
		{
			$editModeBefore = Landing::getEditMode();
			Landing::setEditMode(true);
			try
			{
				$landing = Landing::createInstance($landingId);
			}
			finally
			{
				Landing::setEditMode($editModeBefore);
			}
		}

		return $this->markupEditorBlocks[$landingId] = $landing->exist() ? Intake::findCustomBlock($landing) : null;
	}

	protected function getAiSiteBindingService(): AiSiteBindingService
	{
		return new AiSiteBindingService();
	}

	protected function getAiSiteChatContextService(): AiSiteChatContextService
	{
		return new AiSiteChatContextService();
	}

	protected function getAiSiteChatAvailabilityService(): AiSiteChatAvailabilityService
	{
		return new AiSiteChatAvailabilityService();
	}

	protected function getAiSiteTriggerIntegrationAvailableOverride(): ?bool
	{
		return null;
	}

	/**
	 * A link of the chat carries a request to the editor by a one-time token in the ai_handoff parameter.
	 * The token is redeemed for the opened site only while the chat panel of the site is enabled; otherwise it
	 * stays unused and the refusal is logged. The panel strips the parameter from the address in any case.
	 */
	private function prepareAiSiteEditorHandoff(int $siteId): void
	{
		$this->arResult['AI_SITE_INITIAL_PROMPT'] = '';
		$this->arResult['AI_SITE_HANDOFF_URL_PARAM'] = '';

		$token = $this->request(AiPromptHandoffService::URL_PARAM);
		$token = is_string($token) ? trim($token) : '';
		$userId = $this->getCurrentUserId();
		$proof = $this->request(AiSiteEditOrigin::URL_PARAM);
		if (
			($this->arResult['AI_SITE_TRIGGER_ENABLED'] ?? false) === true
			&& is_string($proof)
			&& $proof !== ''
			&& hash_equals(AiSiteEditOrigin::sign($userId, $siteId), $proof)
		)
		{
			$this->selectAgentEditorChat($userId, $siteId);
		}
		if ($token === '')
		{
			$createdProof = $this->request(AiSiteEditOrigin::CREATED_EDITOR_URL_PARAM);
			$bindingId = (int)($this->arResult['AI_SITE_BINDING_ID'] ?? 0);
			if (
				($this->arResult['AI_SITE_TRIGGER_ENABLED'] ?? false) === true
				&& is_string($createdProof)
				&& hash_equals(AiSiteEditOrigin::signCreatedEditor($userId, $siteId, $bindingId), $createdProof)
			)
			{
				$this->arResult['AI_SITE_TRIGGER_ENTITY_ID'] = $this->getAiSiteBindingService()
					->getAcceptedWorkChatEntityId($bindingId, $userId)
				;

				return;
			}

			return;
		}

		$this->arResult['AI_SITE_HANDOFF_URL_PARAM'] = AiPromptHandoffService::URL_PARAM;
		$handoffService = $this->getAiPromptHandoffService();
		if (($this->arResult['AI_SITE_TRIGGER_ENABLED'] ?? false) !== true)
		{
			$handoffService->logRefusal($userId, AiPromptHandoffService::TARGET_EDITOR, 'no_access', $siteId);

			return;
		}

		$handoff = $handoffService->redeem($token, $userId, AiPromptHandoffService::TARGET_EDITOR, $siteId);
		if ($handoff !== null)
		{
			$this->selectAgentEditorChat($userId, $siteId);
			$this->arResult['AI_SITE_INITIAL_PROMPT'] = mb_substr(
				trim($handoff['prompt']),
				0,
				AiPromptHandoffService::MAX_PROMPT_LENGTH,
			);
		}
	}

	private function selectAgentEditorChat(int $userId, int $siteId): void
	{
		$this->arResult['AI_SITE_TRIGGER_ENTITY_ID'] = AiSiteEditOrigin::getAgentChatEntityId(
			(int)$this->arResult['AI_SITE_BINDING_ID'],
			$userId,
			$siteId,
		);
	}

	protected function getAiPromptHandoffService(): AiPromptHandoffService
	{
		return new AiPromptHandoffService();
	}

	/**
	 * Base executable method.
	 * @return void
	 */
	public function executeComponent(): void
	{
		$init = $this->init();

		if ($init)
		{
			$this->checkParam('SITE_ID', 0);
			$this->checkParam('LANDING_ID', 0);
			$this->checkParam('TYPE', '');
			$this->checkParam('PAGE_URL_URL_SITES', '');
			$this->checkParam('PAGE_URL_LANDINGS', '');
			$this->checkParam('PAGE_URL_LANDING_EDIT', '');
			$this->checkParam('PAGE_URL_LANDING_DESIGN', '');
			$this->checkParam('PAGE_URL_SITE_EDIT', '');
			$this->checkParam('FULL_PUBLICATION', 'N');
			$this->checkParam('PANEL_LIGHT_MODE', 'N');
			$this->checkParam('DONT_LEAVE_AFTER_PUBLICATION', 'N');
			$this->checkParam('DRAFT_MODE', 'N');
			$this->checkParam('LANDING_TPL_PREVIEW_EXIT', '');
			$this->checkParam('PUBLICATION_ERROR_LINK', '');
			$this->checkParam('PARAMS', array());

			$this->forceUpdateNewFolders($this->arParams['SITE_ID']);

			Type::setScope(
				$this->arParams['TYPE']
			);

			Hook::setEditMode();
			Landing::setEditMode();
			$landing = Landing::createInstance($this->arParams['LANDING_ID']);

			// ai
			$this->arResult['AI_TEXT_AVAILABLE'] = \Bitrix\Landing\Connector\Ai::isTextAvailable();
			$this->arResult['COPILOT_AVAILABLE'] = \Bitrix\Landing\Connector\Ai::isCopilotAvailable();
			$this->arResult['AI_TEXT_ACTIVE'] = \Bitrix\Landing\Connector\Ai::isTextActive();
			$this->arResult['AI_IMAGE_AVAILABLE'] = \Bitrix\Landing\Connector\Ai::isImageAvailable();
			$this->arResult['AI_IMAGE_ACTIVE'] = \Bitrix\Landing\Connector\Ai::isImageActive();
			$this->arResult['AI_UNACTIVE_INFO_CODE'] = self::getAiUnactiveInfoCode();

			$this->arResult['AUTO_PUBLICATION_ENABLED'] = \CUserOptions::getOption('landing', 'auto_publication', 'Y') === 'Y';
			$this->arResult['SUCCESS_SAVE'] = $this->request('success') === 'Y';
			$this->arResult['LANDING'] = $landing;
			$this->arResult['FAKE_PUBLICATION'] = !$this->arResult['AUTO_PUBLICATION_ENABLED']
			                                      || ($this->arParams['DRAFT_MODE'] === 'Y')
			                                      || $landing->fakePublication();

			if (
				$this->arParams['TYPE'] === Site\Type::SCOPE_CODE_VIBE
				&& Loader::includeModule('intranet')
			)
			{
				$vibe = Vibe::createBySiteId((int)$this->arParams['SITE_ID']);
				if ($vibe)
				{
					$this->arResult['VIBE'] = $vibe;
					$this->arResult['AI_TEXT_AVAILABLE'] = false;
					$this->arResult['COPILOT_AVAILABLE'] = false;
					$this->arResult['AI_IMAGE_AVAILABLE'] = false;
				}
			}

			if (
				$this->arParams['TYPE'] === 'STORE'
				&& \Bitrix\Main\Loader::includeModule('catalog')
				&& \Bitrix\Catalog\Config\State::isExternalCatalog()
			)
			{
				$landingMeta = $landing->getMeta();
				if (!str_starts_with($landingMeta['TPL_CODE'], 'store-chats'))
				{
					$this->arResult['FAKE_PUBLICATION'] = false;
					$this->arResult['PUBLICATION_ERROR_CODE'] = 'shop1c';
					$this->arResult['PUBLICATION_ERROR_LINK'] = \Bitrix\Landing\Help::getHelpUrl('SHOP1C');
				}
			}
			$this->arResult['~LANDING_FULL_URL'] = $landing->getPublicUrl(
				false,
				true,
				$this->arParams['DRAFT_MODE'] !== 'Y'
			);
			$this->arResult['LANDING_FULL_URL'] = $this->getTimestampUrl(
				$this->arResult['~LANDING_FULL_URL']
			);

			if ($landing->exist())
			{
				\Bitrix\Landing\Site\Version::update($landing->getSiteId(), $landing->getMeta()['SITE_VERSION']);

				$this->arResult['SPECIAL_TYPE'] = $this->getSpecialTypeSiteByLanding($landing);

				// tmp fix for checking crm rights
				if ($this->arResult['SPECIAL_TYPE'] === \Bitrix\Landing\Site\Type::PSEUDO_SCOPE_CODE_FORMS)
				{
					if (Loader::includeModule('crm'))
					{
						if (!\Bitrix\Crm\WebForm\Manager::checkWritePermission())
						{
							$this->addError('LANDING_ERROR_PAGE_NOT_FOUND', '', true);
							parent::executeComponent();
							return;
						}
					}
					$this->checkFormInLanding($landing);
				}

				$this->arResult['SITES_COUNT'] = $this->getSitesCount();
				$this->arResult['PAGES_COUNT'] = $this->getPagesCount($landing->getSiteId());
				$this->arResult['SITE'] = $this->getSites(array(
					'select' => array(
						'DOMAIN_NAME' => 'DOMAIN.DOMAIN'
					),
					'filter' => array(
						'ID' => $landing->getSiteId()
					)
				), true);
				if ($this->arResult['SITE'])
				{
					$this->arResult['SITE'] = array_pop($this->arResult['SITE']);
				}
				else
				{
					\localRedirect($this->getRealFile());
				}
				$this->arResult['IS_CREATED_BY_AI_SCENARIO'] = (new CreateAiSiteChecker())->isSiteCreated($landing->getSiteId());
				$aiSitesEnabled = Copilot\Manager::isAiSitesEnabled();
				$isAiSiteUiEnabled = (bool)$this->arResult['IS_CREATED_BY_AI_SCENARIO'] && $aiSitesEnabled;
				$this->arResult['SHOW_AI_ASSISTANT_PANEL'] =
					$aiSitesEnabled
					&& $this->isAiAssistantPanelSupportedSiteType()
					&& $this->arResult['SPECIAL_TYPE'] !== Site\Type::PSEUDO_SCOPE_CODE_FORMS
				;
				if ($this->arResult['SHOW_AI_ASSISTANT_PANEL'])
				{
					$widgetDataProvider = new WidgetDataProvider();
					$this->arResult += $isAiSiteUiEnabled
						? $widgetDataProvider->getDataWithoutRecentDialog()
						: $widgetDataProvider->getData()
					;
				}
				else
				{
					$this->arResult['AI_ASSISTANT_DIALOG_ID'] = '';
					$this->arResult['IM_APPLICATION_DATA'] = [];
				}
				// disable optimisation
				if (\Bitrix\Landing\Manager::isB24())
				{
					$asset = \Bitrix\Main\Page\Asset::getInstance();
					$asset->disableOptimizeCss();
					$asset->disableOptimizeJs();
				}
				// can publication / edit settings for page?
				if ($this->arResult['SPECIAL_TYPE'])
				{
					$this->arResult['CAN_PUBLICATION_PAGE'] = true;
					$this->arResult['CAN_PUBLICATION_SITE'] = true;
				}
				else
				{
					$canPublication = Manager::checkFeature(
						Manager::FEATURE_PUBLICATION_PAGE,
						array(
							'filter' => array(
								'!ID' => $landing->getId()
							)
						)
					);
					$this->arResult['CAN_PUBLICATION_PAGE'] = $canPublication;
					if ($canPublication)
					{
						$canPublication = Manager::checkFeature(
							Manager::FEATURE_PUBLICATION_SITE,
							array(
								'filter' => array(
									'!ID' => $landing->getSiteId()
								),
								'type' => $this->arParams['TYPE']
							)
						);
						$this->arResult['CAN_PUBLICATION_SITE'] = $canPublication;
					}
				}
				$rights = Rights::getOperationsForSite(
					$landing->getSiteId()
				);
				$this->arResult['CAN_SETTINGS_SITE'] = in_array(
					Rights::ACCESS_TYPES['sett'],
					$rights
				);
				$this->arResult['CAN_PUBLIC_SITE'] = in_array(
					Rights::ACCESS_TYPES['public'],
					$rights
				);
				$this->arResult['CAN_EDIT_SITE'] = in_array(
					Rights::ACCESS_TYPES['edit'],
					$rights
				);
				$this->prepareAiSiteEditorTriggerData(
					(int)$landing->getSiteId(),
					(int)$landing->getId(),
					(string)($this->arResult['SITE']['TITLE'] ?? ''),
					(string)$landing->getTitle(),
					$isAiSiteUiEnabled,
					(bool)$this->arResult['CAN_EDIT_SITE'],
					$this->isAiSiteEditorShellContext(),
				);
				$this->prepareAiSiteEditorHandoff((int)$landing->getSiteId());
				$this->arResult['TOP_PANEL_CONFIG'] = $this->getTopPanelConfig(
					$landing,
					$this->arResult['SITE'],
					$rights
				);

				// params for analytics
				if ($this->arResult['SPECIAL_TYPE'] === Site\Type::PSEUDO_SCOPE_CODE_FORMS)
				{
					$tools =Metrika\Tools::CrmForms;
					$category = Metrika\Categories::CrmForms;
				}
				else
				{
					$tools = Metrika\Tools::getBySiteType($this->arParams['TYPE']);
					$category = Metrika\Categories::getBySiteType($this->arParams['TYPE']);
				}
				$metrika = new Metrika\Metrika(
					$category,
					Metrika\Events::openMarket,
					$tools,
				);
				$metrikaStyle = clone $metrika;

				$urlAddParams = [];
				if ($this->arResult['SPECIAL_TYPE'])
				{
					$urlAddParams['specType'] = $this->arResult['SPECIAL_TYPE'];
				}
				$urlAddParamsStyle = $urlAddParams;

				$this->arParams['PAGE_URL_LANDING_ADD'] =
					$metrika
						->setSection(Metrika\Sections::page)
						->setSubSection('from_pages_navigator')
						->parametrizeUri($this->getUrlAdd(false, $urlAddParams))
				;

				$urlAddParamsStyle['replaceLid'] = $this->arParams['LANDING_ID'];
				$urlAddStyle = $this->getUrlAdd(
					false,
					$urlAddParamsStyle,
					Manager::getMarketCollectionCode('form_minisite')
				);
				$this->arParams['PAGE_URL_LANDING_REPLACE_FROM_STYLE'] =
					$metrikaStyle
						->setSection(Metrika\Sections::blockStyle)
						->setElement('create_template_button')
						->parametrizeUri($urlAddStyle)
				;

				if (Loader::includeModule('bitrix24'))
				{
					$this->arResult['LICENSE'] = \CBitrix24::getLicenseType();
				}

				$formId = $this->getFormIdByLandingId($landing->getId());
				$this->arResult['FORM_VERIFICATION_REQUIRED'] = $formId && !self::isFormVerified($formId);
				$this->arResult['VERIFY_FORM_ID'] = $formId;

				if ($this->arResult['SPECIAL_TYPE'] == Site\Type::PSEUDO_SCOPE_CODE_FORMS)
				{
					$crmFormEditorData = $formId ? $this->getCrmFormEditorData($formId) : [];
					if (
						isset($crmFormEditorData['formOptions'])
						&& is_array($crmFormEditorData['formOptions'])
						&& isset($crmFormEditorData['formOptions']['name'])
					)
					{
						$this->arResult['FORM_NAME'] = $crmFormEditorData['formOptions']['name'];
					}
				}
				$this->arResult['IS_AREA'] = TemplateRef::landingIsArea($landing->getId());
				$this->arResult['MARKUP_EDITOR'] = $this->getMarkupEditorOption((int)$landing->getId());
				$this->arResult['MARKUP_AI_TURN'] = $this->getMarkupAiTurnOptions((int)$landing->getId());

				$this->onLandingView();
				$this->onEpilog();
			}
			else
			{
				$this->addError('LANDING_ERROR_PAGE_NOT_FOUND', '', true);
			}


			// some errors?
			$this->setErrors(
				$landing->getError()->getErrors()
			);
		}

		parent::executeComponent();
	}

	private static function isFormVerified(int $formId): bool
	{
		if (Loader::includeModule('bitrix24'))
		{
			$validatedLicenseType = [
				'project',
				'demo'
			];

			if (in_array(\CBitrix24::getLicenseType(), $validatedLicenseType, true))
			{
				return (new \Bitrix\Bitrix24\PhoneVerify(
					self::PHONE_VERIFY_ENTITY_FORM,
					$formId
				))->isVerified();
			}
		}

		return true;
	}

	private function getFormIdByLandingId(int $landingId): ?int
	{
		static $formId = null;

		if ($formId === null && Loader::includeModule('crm'))
		{
			$res = \Bitrix\Crm\WebForm\Internals\LandingTable::getList([
				'select' => [
					'FORM_ID'
				],
				'filter' => [
					'LANDING_ID' => $landingId,
				]
			]);

			if ($row = $res->fetch())
			{
				$formId = (int)$row['FORM_ID'];
			}
		}

		return $formId;
	}
}
