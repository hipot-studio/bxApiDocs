<?php if (!defined("B_PROLOG_INCLUDED") || B_PROLOG_INCLUDED !== true)
{
	die();
}

use Bitrix\Main\Application;
use Bitrix\Main\Errorable;
use Bitrix\Main\Event;
use Bitrix\Main\EventResult;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Engine\ActionFilter;
use Bitrix\Main\Localization\LanguageTable;
use Bitrix\Main;
use Bitrix\Rest\Engine\Access;
use Bitrix\Rest\Engine\Access\HoldEntity;
use Bitrix\Rest\Internal\Entity\Application\AppInstallCompletionMode;
use Bitrix\Rest\Internal\Integration\Bitrix24\TariffAccessService;
use Bitrix\Rest\Internal\Service\Integration\IntegrationProblemPresenter;
use Bitrix\Main\Loader;
use Bitrix\Rest\Preset\Data\Element;
use Bitrix\Rest\Preset\Provider;
use Bitrix\Main\SystemException;
use Bitrix\Rest\Url\DevOps;
use Bitrix\Rest\Analytic;
use Bitrix\UI\Toolbar\Facade\Toolbar;
use Bitrix\Rest\Internal;
use Bitrix\Rest\Infrastructure;


Loc::loadMessages(__FILE__);

class RestIntegrationEditComponent extends CBitrixComponent implements Main\Engine\Contract\Controllerable
{
	private $lengthSecretPassword = 6;
	protected $error = [];

	/**
	 * Check required params.
	 *
	 * @throws SystemException
	 */
	protected function checkRequiredParams()
	{
		if (empty($this->arParams["ELEMENT_CODE"]))
		{
			throw new SystemException('Error: ELEMENT_CODE parameter missing.');
		}

		return true;
	}

	protected function listKeysSignedParameters()
	{
		return [
			'ID',
			'ELEMENT_CODE',
			'SET_TITLE',
			'PATH_TO_IFRAME'
		];
	}

	protected function initParams()
	{
		$this->arParams['ID'] = isset($this->arParams['ID']) ? intVal($this->arParams['ID']) : 0;
		$this->arParams['SET_TITLE'] = isset($this->arParams['SET_TITLE']) ? $this->arParams['SET_TITLE'] == 'Y' : true;
		$this->arParams['ELEMENT_CODE'] = isset($this->arParams['ELEMENT_CODE']) ? $this->arParams['ELEMENT_CODE'] : '';
		$this->arParams['PATH_TO_IFRAME'] = isset($this->arParams['PATH_TO_IFRAME']) ? $this->arParams['PATH_TO_IFRAME'] : '';

		$request = Application::getInstance()->getContext()->getRequest();
		$this->arParams['NEED_GRID_OPEN'] = ($request->getPost("needGridOpen") === 'false')? false:true;
	}

	protected function getSavedData($result)
	{
		if ($result['ID'] > 0)
		{
			$data = Provider::getIntegration($result['ID']);
		}

		if (empty($data))
		{
			$this->error[] = Loc::getMessage('REST_INTEGRATION_EDIT_ERROR_NOT_FOUND');
		}
		else
		{
			$result = array_merge($result, $data);
		}

		return $result;
	}

	/**
	 * @throws SystemException
	 */
	protected function processResultData()
	{
		global $USER;
		$result = [
			'ERROR_MESSAGE' => [],
		];
		$userAccessModel = Internal\Access\User\Model\RestUserModel::createFromId((int)$USER?->GetID());
		$isAdmin = $userAccessModel->isAdmin();
		$userId = $userAccessModel->getId();
		$params = $this->arParams;
		$presetData = Element::get($params['ELEMENT_CODE']);

		if (!empty($params['ELEMENT_CODE']) && !empty($presetData))
		{
			$result['TITLE'] = $presetData['TITLE'];
			$result['ELEMENT_CODE'] = $presetData['ELEMENT_CODE'];
			$result['DESCRIPTION'] = $presetData['DESCRIPTION'];
			$result['DESCRIPTION_FULL'] = $presetData['DESCRIPTION_FULL'] ?? null;

			if (!isset($presetData['OPTIONS']['QUERY_NEEDED']) || $presetData['OPTIONS']['QUERY_NEEDED'] !== 'D')
			{
				$result['QUERY_NEEDED'] = $presetData['OPTIONS']['QUERY_NEEDED'] ?? null;
				$result['ERROR_MESSAGE'][] = Loc::getMessage(
					'REST_INTEGRATION_EDIT_ATTENTION_USES_WEBHOOK_MSGVER_1',
					[
						'[strong]' => '<strong>',
						'[/strong]' => '</strong>',
						'[article_link]' => '<a href="'.\Bitrix\UI\Util::getArticleUrlByCode('12337906').'" >',
						'[/article_link]' => '</a>'
					]
				);
			}
			else
			{
				$result['QUERY_NEEDED'] = 'D';
			}
		}

		$result['ID'] = $params['ID'];
		$result = $this->getSavedData($result);

		$accessChecker = new Internal\Access\Preset\PresetAccessChecker($userAccessModel);
		if (empty($result['ID']))
		{
			$accessChecker->ensureCanCreateOwn($presetData);
		}
		else if ($userId === (int)$result['USER_ID'])
		{
			$accessChecker->ensureCanEditOwn($presetData);
		}
		else
		{
			$accessChecker->ensureCanEdit($presetData);
		}

		if (!$isAdmin && (int)$userId !== (int)$result['USER_ID'])
		{
			throw new SystemException(Loc::getMessage('REST_INTEGRATION_EDIT_ERROR_ACCESS_DENIED'));
		}

		if (
			$isAdmin
			&& $userId !== (int)$result['USER_ID']
			&& $result['QUERY_NEEDED'] !== 'D'
			&& !empty($result['PASSWORD_DATA_PASSWORD'])
		)
		{
			$result['READ_ONLY'] = 'Y';
			$secret = str_repeat('*', $this->lengthSecretPassword);
			$result['PASSWORD_DATA_URL'] = str_replace(
				$result['PASSWORD_DATA_PASSWORD'],
				$secret,
				$result['PASSWORD_DATA_URL']
			);
			$result['PASSWORD_DATA_PASSWORD'] = $secret;
		}

		if (!empty($this->error))
		{
			throw new SystemException(implode(', ', $this->error));
		}

		if (!empty($presetData['OPTIONS']['QUERY']))
		{
			$result['QUERY'] = $this->prepareQuery($result['QUERY'], $presetData['OPTIONS']['QUERY']);
		}

		unset($result['OUTGOING']);

		$blockList = [];
		if ($presetData['OPTIONS']['BOT_NEEDED'] !== 'D')
		{
			if ($result['BOT_ID'] > 0 && isset($result['QUERY']))
			{
				foreach ($result['QUERY'] as &$queryList)
				{
					foreach ($queryList['ITEMS'] as &$query)
					{
						if ($query['title'] === 'BOT_ID')
						{
							$query['value'] = $result['BOT_ID'];
						}
						if ($query['title'] === 'CLIENT_ID')
						{
							$query['value'] = $result['BOT_DATA_APP_ID'];
						}
					}
				}
				unset($queryList, $query);
			}
			$blockList[] = 'BOT';
		}
		if (!isset($presetData['OPTIONS']['QUERY_NEEDED']) || $presetData['OPTIONS']['QUERY_NEEDED'] !== 'D')
		{
			$blockList[] = 'INCOMING';
		}
		if ($presetData['OPTIONS']['OUTGOING_NEEDED'] !== 'D')
		{
			$blockList[] = 'OUTGOING';
		}
		if ($presetData['OPTIONS']['WIDGET_NEEDED'] !== 'D')
		{
			$blockList[] = 'WIDGET';
		}
		if ($presetData['OPTIONS']['APPLICATION_NEEDED'] !== 'D')
		{
			$blockList[] = 'APPLICATION';

			$result['HAS_APPLICATION_PAGE'] = !AppInstallCompletionMode::isApiOnly(
				$result['APPLICATION_LANG_DATA'] ?? []
			);

			// onlyApi means the application has no page (no menu titles).
			$result['APPLICATION_ONLY_API'] = $result['HAS_APPLICATION_PAGE'] ? 'N' : 'Y';
			$installCompletionMode = AppInstallCompletionMode::tryFrom(
				(string)($result['APPLICATION_DATA_INSTALL_COMPLETION_MODE'] ?? '')
			) ?? AppInstallCompletionMode::Immediate;
			$result['APPLICATION_INSTALL_COMPLETION_MODE'] = $installCompletionMode->value;

			// Saving the form never installs or uninstalls the application, so a mode switch leaves
			// INSTALLED behind until the admin reinstalls. Offer the reinstall action for that state
			// as well, otherwise clearing the install URL hides the only way to complete the switch.
			$isApplicationInstalled = ($result['APPLICATION_DATA_INSTALLED'] ?? null) === 'Y';
			$result['APPLICATION_MODE_MISMATCH'] =
				$installCompletionMode === AppInstallCompletionMode::Immediate
				&& !$isApplicationInstalled;

			$result['ALLOW_ZIP_APPLICATION'] = \Bitrix\Main\ModuleManager::isModuleInstalled("bitrix24");
			$result['APPLICATION_MODE'] = [
				'SERVER' => Provider::APP_MODE_SERVER,
				'ZIP' => Provider::APP_MODE_ZIP
			];
		}
		$result['BLOCK_LIST'] = $blockList;

		$result['APPLICATION_MODE_SAVED'] = \CRestUtil::isStatic((string)($result['APPLICATION_DATA_URL'] ?? ''))
			? Provider::APP_MODE_ZIP
			: Provider::APP_MODE_SERVER;

		$result['SCOPE_NEEDED'] = (!isset($presetData['OPTIONS']['SCOPE_NEEDED']) || $presetData['OPTIONS']['SCOPE_NEEDED'] !== 'D') ? 'Y' : 'N';

		if ($presetData['OPTIONS']['APPLICATION_NEEDED'] !== 'D' || $presetData['OPTIONS']['WIDGET_NEEDED'] !== 'D')
		{
			$result['LANG_LIST_AVAILABLE'] = [];
			$dbRes = LanguageTable::getList(
				[
					'order' => [
						'DEF' => 'DESC',
						'NAME' => 'ASC',
					],
					'filter' => [
						'=ACTIVE' => 'Y',
					],
					'select' => [
						'LID',
						'NAME',
					],
				]
			);
			while ($lang = $dbRes->fetch())
			{
				$result['LANG_LIST_AVAILABLE'][$lang['LID']] = $lang['NAME'];
			}
		}

		/* Set title */
		if ($this->arParams['SET_TITLE'])
		{
			$GLOBALS['APPLICATION']->SetTitle($result['TITLE']);
		}

		$context = Application::getInstance()->getContext();
		$lang = $context->getLanguage();
		$result['IS_HTTPS'] = $context->getRequest()->isHttps();
		if (!$result['IS_HTTPS'])
		{
			$result['ERROR_MESSAGE'][] = Loc::getMessage('REST_INTEGRATION_EDIT_ERROR_NO_HTTPS');
		}
		$result['IS_NEW_OPEN'] = $this->request->getPost('NEW_OPEN') === 'Y';

		$result['LANG_LIST'] = $this->getLanguageList();
		$exampleUri = Application::getInstance()->getLicense()->getDomainStoreLicense() . '/example_b24/';

		$result['URI_METHOD_INFO'] = $exampleUri . 'redirect.php?lang=' . $lang . '&method=';
		$result['URI_EXAMPLE_DOWNLOAD'] = $exampleUri . '?encode=' . SITE_CHARSET . '&type=';

		if (
				(
					!empty($result['PASSWORD_DATA_PASSWORD'])
					&& HoldEntity::is(HoldEntity::TYPE_WEBHOOK, $result['PASSWORD_DATA_PASSWORD'])
				)
				|| (
					!empty($result['APPLICATION_DATA_CLIENT_ID'])
					&& HoldEntity::is(HoldEntity::TYPE_APP, $result['APPLICATION_DATA_CLIENT_ID'])
				)
		)
		{
			$result['ERROR_MESSAGE'][] = Loc::getMessage('REST_INTEGRATION_EDIT_HOLD_DUE_TO_OVERLOAD');
		}

		foreach (IntegrationProblemPresenter::getMessages($result) as $problem)
		{
			$result['ERROR_MESSAGE'][] = htmlspecialcharsbx($problem);
		}

		if ($this->arParams['IFRAME'])
		{
			Toolbar::addEditableTitle();
		}

		$this->arResult = $result;

		return true;
	}

	protected function getLanguageList()
	{
		$result = [
			LANGUAGE_ID
		];
		if (Loader::includeModule('bitrix24'))
		{
			$result[] = \CBitrix24::getLicensePrefix();
		}
		else
		{
			$dbSites = \CSite::getList(
				'sort',
				'asc',
				[
					'DEFAULT' => 'Y',
					'ACTIVE' => 'Y'
				]
			);
			if (($site = $dbSites->fetch()) && isset($site['LANGUAGE_ID']))
			{
				$result[] = $site['LANGUAGE_ID'];
			}
		}

		return array_unique($result);
	}

	protected function prepareQuery($dataQuery, $presetQuery)
	{
		$result = [];
		if (is_array($presetQuery))
		{
			if (!is_null($dataQuery))
			{
				foreach ($presetQuery as $query)
				{
					if (!isset($query['CODE']) || !is_string($query['CODE']))
					{
						continue;
					}
					$query['METHOD'] = (!empty($dataQuery[$query['CODE']]['METHOD']))
						? $dataQuery[$query['CODE']]['METHOD'] : $query['METHOD'];
					$query['ITEMS'] = (!empty($dataQuery[$query['CODE']]['ITEMS']))
						? $dataQuery[$query['CODE']]['ITEMS'] : [];

					$result[$query['CODE']] = $query;
				}
			}
			else
			{
				$result = array_column($presetQuery, null, 'CODE');
			}
		}

		return $result;
	}

	public function executeComponent()
	{
		try
		{
			$this->initParams();
			$this->checkRequiredParams();
			$this->checkAccess();
			$this->processResultData();
			$this->includeComponentTemplate();
		}
		catch (SystemException $e)
		{
			ShowError($e->getMessage());
		}
	}

	private function getRequestData()
	{
		$result = [];
		$request = Application::getInstance()->getContext()->getRequest();
		$items = $request->getPostList();
		$allowedKeys = [
			'ID',
			'TITLE',
			'SCOPE',
			'QUERY',
			'OUTGOING_HANDLER_URL',
			'OUTGOING_EVENTS',
			'APPLICATION_INSTALL_COMPLETION_MODE',
			'APPLICATION_NEEDED',
			'APPLICATION_EVENTS',
			'OUTGOING_NEEDED',
			'WIDGET_NEEDED',
			'WIDGET_HANDLER_URL',
			'WIDGET_LIST',
			'WIDGET_LANG_LIST',
			'BOT_HANDLER_URL',
			'MODE',
			'BOT_NAME',
			'BOT_TYPE',
			'APPLICATION_URL_HANDLER',
			'APPLICATION_URL_INSTALL',
			'APPLICATION_MOBILE',
			'APPLICATION_LANG_NAME',
		];

		foreach ($items as $code => $value)
		{
			if (!in_array($code, $allowedKeys, true))
			{
				continue;
			}
			if (is_array($value))
			{
				if ($code == 'QUERY')
				{
					foreach ($value as $section => $data)
					{
						$result[$code][$section] = [
							'METHOD' => $data['METHOD']
						];
						if (!empty($data['ITEMS']['title']))
						{
							foreach ($data['ITEMS']['title'] as $k => $title)
							{
								$result[$code][$section]['ITEMS'][] = [
									'title' => $title,
									'value' => $data['ITEMS']['value'][$k]
								];
							}
						}
					}
				}
				else
				{
					foreach ($value as $k => $val)
					{
						$result[$code][$k] = $val;
					}
				}
			}
			else
			{
				$result[$code] = $value;
			}
		}

		return $result;
	}

	public function saveDataAction()
	{
		$requestData = $this->getRequestData();

		$integrationId = (isset($requestData['ID']) && (int)$requestData['ID'] > 0)
			? (int)$requestData['ID']
			: (int)($this->arParams['ID'] ?? null);

		if (!$this->canEditIntegrationById($integrationId))
		{
			return [
				'helperCode' => (new TariffAccessService())->isVibePlusTariffLineAvailable()
					? 'limit_why_pay_tariff_vibe'
					: 'limit_subscription_market_access_buy_marketplus',
			];
		}

		if (
			!Access::isAvailable()
			|| !Access::isAvailableCount(Access::ENTITY_TYPE_INTEGRATION, $requestData['ID'])
		)
		{
			return [
				'helperCode' => (new TariffAccessService())->isVibePlusTariffLineAvailable()
					? 'limit_why_pay_tariff_vibe'
					: Access::getHelperCode(
						Access::ACTION_INSTALL,
						Access::ENTITY_TYPE_INTEGRATION,
						$requestData['ID'],
					),
			];
		}

		$result = Provider::saveIntegration($requestData, $this->arParams['ELEMENT_CODE'], $this->arParams['ID']);

		if (($requestData['MODE'] ?? null) !== 'GEN_SAVE')
		{
			$result['redirectUrl'] = DevOps::getInstance()->getListUrl('ID', 'DESC');
		}

		return $result;
	}

	private function canEditIntegrationById(?int $integrationId): bool
	{
		$availabilityTool = \Bitrix\Rest\Infrastructure\IntegrationAvailabilityTool::createByDefault();
		if ((int)$integrationId > 0)
		{
			$integration = \Bitrix\Rest\Repository\Container::getInstance()
				->getIntegrationRepository()
				->getById($integrationId)
			;

			return $integration && $availabilityTool->isAvailable($integration);
		}

		return $availabilityTool->canUseIntegration();
	}

	public function getNewIntegrationUrlAction()
	{
		$result = [];
		$code = $this->request->getPost('code');

		if (
			!Access::isAvailable()
			|| !Access::isAvailableCount(Access::ENTITY_TYPE_INTEGRATION)
		)
		{
			$result['helperCode'] = (new TariffAccessService())->isVibePlusTariffLineAvailable()
				? 'limit_why_pay_tariff_vibe'
				: Access::getHelperCode(Access::ACTION_INSTALL, Access::ENTITY_TYPE_INTEGRATION);
			return $result;
		}

		if (!empty($code))
		{
			$presetData = Element::get($code);
			if (!empty($presetData['OPTIONS']) && $presetData['ACTIVE'] === 'Y')
			{
				$saveData = [
					'ELEMENT_CODE' => $presetData['ELEMENT_CODE'],
					'TITLE' => $presetData['TITLE'] ?? null,
					'PASSWORD_ID' => $presetData['WEBHOOK']['ID'] ?? null,
					'SCOPE' => $presetData['OPTIONS']['SCOPE'] ?? null,
					'QUERY' => $this->prepareQuery(null, $presetData['OPTIONS']['QUERY'] ?? null),
					'OUTGOING_EVENTS' => $presetData['OPTIONS']['OUTGOING_EVENTS'] ?? null,
					'OUTGOING_NEEDED' => $presetData['OPTIONS']['OUTGOING_NEEDED'] ?? null,
					'WIDGET_LIST' => $presetData['OPTIONS']['WIDGET_LIST'] ?? null,
					'WIDGET_NEEDED' => $presetData['OPTIONS']['WIDGET_NEEDED'] ?? null,
				];

				$data = Provider::saveIntegration($saveData, $saveData['ELEMENT_CODE']);
				if (!empty($data['ID']))
				{
					Analytic::logToFile(
						'integrationCreated',
						'integration' . $data['ID'],
						$saveData['ELEMENT_CODE'],
						'code'
					);
					Analytic::logToFile(
						'integrationCreated',
						'integration' . $data['ID'],
						$saveData['TITLE'],
						'title'
					);
					$result['url'] = DevOps::getInstance()->getIntegrationEditUrl($data['ID'], $saveData['ELEMENT_CODE']);
				}
				else
				{
					$result['error'] = is_array($data['errors']) ? implode(', ', $data['errors']) : $data['errors'];
				}
			}
		}

		return $result;
	}

	public function analyticAction()
	{
		return false;
	}

	public function deleteAction()
	{
		return Provider::deleteIntegration((int) $this->arParams['ID']);
	}

	protected function checkAccess(): void
	{
		$fullEventName = Main\Engine\Controller::getFullEventName(
			Main\Engine\Controller::EVENT_ON_BEFORE_ACTION
		);
		$eventManager = Main\EventManager::getInstance();
		$prefilters = $this->getDefaultPreFilters();

		$handlersToRemove = [];
		foreach ($prefilters as $filter)
		{
			$handlersToRemove[] = $eventManager->addEventHandler('rest', $fullEventName, [$filter, Main\Engine\Controller::EVENT_ON_BEFORE_ACTION]);
		}

		$event = new Event('rest', $fullEventName, ['controller' => $this]);
		$event->send($this);

		foreach ($event->getResults() as $eventResult)
		{
			if ($eventResult->getType() != EventResult::SUCCESS)
			{
				$handler = $eventResult->getHandler();
				if ($handler instanceof Errorable)
				{
					$errors = $handler->getErrors();
					/** @var Main\Error $error */
					$error = reset($errors);
					throw new Main\AccessDeniedException($error->getMessage());
				}

				throw new Main\AccessDeniedException();
			}
		}
		foreach ($handlersToRemove as $handlerId)
		{
			$eventManager->removeEventHandler('rest', $fullEventName, $handlerId);
		}
	}

	protected function getDefaultPreFilters(): array
	{
		return [
			new ActionFilter\Authentication(),
			new Infrastructure\Controller\ActionFilter\IntranetUser(),
		];
	}

	public function configureActions()
	{
		$prefilters = [
			...$this->getDefaultPreFilters(),
			new ActionFilter\Csrf(),
			new ActionFilter\HttpMethod(
				[ActionFilter\HttpMethod::METHOD_POST]
			),
		];

		return [
			'saveData' => [
				'prefilters' => $prefilters,
			],
			'getNewIntegrationUrl' => [
				'prefilters' => $prefilters,
			],
			'analytic' => [
				'prefilters' => $prefilters,
			],
			'delete' => [
				'prefilters' => $prefilters,
			]
		];
	}
}
