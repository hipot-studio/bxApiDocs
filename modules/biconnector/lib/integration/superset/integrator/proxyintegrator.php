<?php

namespace Bitrix\BIConnector\Integration\Superset\Integrator;

use Bitrix\BIConnector\Access\Table\ExportRightsService;
use Bitrix\BIConnector\Configuration\Feature;
use Bitrix\BIConnector\Integration\Superset\CultureFormatter;
use Bitrix\BIConnector\Integration\Superset\Integrator\Dto\SqlExecutionContext;
use Bitrix\BIConnector\Integration\Superset\Integrator\Dto\User;
use Bitrix\BIConnector\Integration\Superset\Integrator\Logger\IntegratorEventLogger;
use Bitrix\BIConnector\Integration\Superset\Integrator\Logger\IntegratorLogger;
use Bitrix\BIConnector\Integration\Superset\Integrator\Request\IntegratorRequest;
use Bitrix\BIConnector\Integration\Superset\Integrator\Request\Middleware;
use Bitrix\BIConnector\Integration\Superset\Model\SupersetDashboard;
use Bitrix\BIConnector\Integration\Superset\Model\SupersetDashboardTable;
use Bitrix\BIConnector\Integration\Superset\Registrar;
use Bitrix\BIConnector\Integration\Superset\Integrator\Request\IntegratorResponse;
use Bitrix\BIConnector\Integration\Superset\SupersetStatusOptionContainer;
use Bitrix\BIConnector\Integration\Superset\SupersetUserLogin;
use Bitrix\BIConnector\Superset\Config\ConfigContainer;
use Bitrix\BIConnector\Superset\Operation\OperationIntentService;
use Bitrix\BIConnector\Superset\Operation\OperationIntentTable;
use Bitrix\Main\Application;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Error;
use Bitrix\Main\IO;
use Bitrix\Main\ModuleManager;
use Bitrix\Main\Type\Date;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Web\Json;

class ProxyIntegrator implements IntegratorInterface, DashboardSourceReaderInterface
{
	private const PROXY_ACTION_REGISTER_PORTAL = '/portal/register';
	private const PROXY_ACTION_VERIFY_PORTAL = '/portal/verify';
	private const PROXY_ACTION_START_SUPERSET = '/instance/start';
	private const PROXY_ACTION_FREEZE_SUPERSET = '/instance/freeze';
	private const PROXY_ACTION_UNFREEZE_SUPERSET = '/instance/unfreeze';
	private const PROXY_ACTION_SUSPEND_SUPERSET = '/instance/suspend';
	private const PROXY_ACTION_RESUME_SUPERSET = '/instance/resume';
	private const PROXY_ACTION_DELETE_SUPERSET = '/instance/delete';
	private const PROXY_ACTION_CHANGE_BI_TOKEN_SUPERSET = '/instance/changeToken';
	private const PROXY_ACTION_REFRESH_DOMAIN_CONNECTION = '/instance/refreshDomain';
	private const PROXY_ACTION_CLEAR_CACHE = '/instance/clearCache';
	private const PROXY_ACTION_OPERATION_STATUS = '/instance/operation/status';
	private const PROXY_ACTION_CLEAR_PERMISSION_CACHE = '/instance/clearPermissionCache';
	private const PROXY_ACTION_CLEAR_TABLES_CACHE = '/instance/clearTablesCache';
	private const PROXY_ACTION_TIMEZONE_SET = '/timezone/set';
	private const PROXY_ACTION_ENTITY_LINKS_SET = '/entityLinks/set';
	private const PROXY_ACTION_LIST_DASHBOARD = '/dashboard/list';
	private const PROXY_ACTION_DASHBOARD_DETAIL = '/dashboard/get';
	private const PROXY_ACTION_GET_EMBEDDED_DASHBOARD_CREDENTIALS = '/dashboard/embedded/get';
	private const PROXY_ACTION_GET_DEMO_EMBEDDED_CREDENTIALS = '/dashboard/demo/embedded/get';
	private const PROXY_ACTION_COPY_DASHBOARD = '/dashboard/copy';
	private const PROXY_ACTION_EXPORT_DASHBOARD = '/dashboard/export';
	private const PROXY_ACTION_DELETE_DASHBOARD = '/dashboard/delete';
	private const PROXY_ACTION_IMPORT_DASHBOARD = '/dashboard/import';
	private const PROXY_ACTION_CREATE_USER = '/user/create';
	private const PROXY_ACTION_GET_LOGIN_URL = '/user/getLoginUrl';
	private const PROXY_ACTION_UPDATE_USER = '/user/update';
	private const PROXY_ACTION_USER_ACTIVATE = '/user/activate';
	private const PROXY_ACTION_USER_DEACTIVATE = '/user/deactivate';
	private const PROXY_ACTION_USER_SET_EMPTY_ROLE = '/user/setEmptyRole';
	private const PROXY_ACTION_USER_SYNC_PROFILE = '/user/syncProfile';
	private const PROXY_ACTION_UPDATE_DASHBOARD = '/dashboard/update';
	private const PROXY_ACTION_CREATE_EMPTY_DASHBOARD = '/dashboard/createEmpty';
	private const PROXY_ACTION_SET_DASHBOARD_OWNER = '/dashboard/setOwner';
	private const PROXY_ACTION_GET_DATASET = '/dataset/get';
	private const PROXY_ACTION_GET_DATASET_BY_NAME = '/dataset/getByName';
	private const PROXY_ACTION_CREATE_DATASET = '/dataset/create';
	private const PROXY_ACTION_CREATE_VIRTUAL_DATASET = '/dataset/createVirtual';
	private const PROXY_ACTION_CREATE_DATASET_FROM_SQL = '/dataset/createFromSql';
	private const PROXY_ACTION_UPDATE_DATASET = '/dataset/update';
	private const PROXY_ACTION_DELETE_DATASET = '/dataset/delete';
	private const PROXY_ACTION_GET_DATASET_URL = '/dataset/getUrl';
	private const PROXY_ACTION_GET_DATASET_CREATE_URL = '/dataset/getCreateUrl';
	private const PROXY_ACTION_LIST_TABLES = '/table/list';
	private const PROXY_ACTION_GET_TABLE_METADATA = '/table/getMetadata';
	private const PROXY_ACTION_SQLLAB_EXECUTE = '/sqllab/execute';
	private const PROXY_ACTION_GET_CHART = '/chart/get';
	private const PROXY_ACTION_CREATE_CHART = '/chart/create';
	private const PROXY_ACTION_UPDATE_CHART = '/chart/update';
	private const PROXY_ACTION_DELETE_CHART = '/chart/delete';
	private const PROXY_ACTION_GET_UNUSED_ELEMENTS = '/unusedElements/get';
	private const PROXY_ACTION_DELETE_UNUSED_ELEMENTS = '/unusedElements/delete';
	private const PROXY_ACTION_GET_DASHBOARD_DATASETS = '/dashboard/datasets';
	private const PROXY_ACTION_LIST_DATASET_BY_TABLE_NAME = '/dataset/listByTableName';
	private const PROXY_ACTION_DATASET_INIT_REQUIRED_DATASET = '/dataset/initRequiredDataset';
	private const PROXY_ACTION_GET_DASHBOARD_REUSED_OBJECTS = '/dashboard/getReusedObjects';
	private const PROXY_ACTION_SET_SUBSCRIPTION_EXPIRATION = '/subscription/expiration';
	private const PROXY_ACTION_SET_SUBSCRIPTION_REQUIRE = '/subscription/require';
	private const PROXY_ACTION_GET_DASHBOARD_OVERVIEW = '/dashboard/getOverview';
	private const PROXY_ACTION_GET_FILTER_VALUES = '/dashboard/getFilterValues';
	private const PROXY_ACTION_LIST_CHART = '/chart/list';
	private const PROXY_ACTION_LIST_DATASET = '/dataset/list';
	private const PROXY_ACTION_LIST_PHYSICAL_DATASET = '/dataset/listPhysical';
	private const PROXY_ACTION_CHART_IMAGE_WIDGET = '/chartImage/widget';
	private const PROXY_ACTION_CHART_IMAGE_FREE = '/chartImage/free';

	private const PROXY_EXTENDED_STREAM_TIMEOUT = 90;
	private const ACT_AS_PARAM = 'useActAs';
	private const COMPANY_STRUCTURE_FULL_ACCESS_PARAM = 'companyStructureFullAccess';
	private const SQL_UPDATE_PROXY_VERSION = '26.1400.0';
	private const PROXY_DEMO_STREAM_TIMEOUT = 8;

	/**
	 * Answer bounds of the chart pictures. The proxy bounds the whole call by 90 and 60 seconds and answers 521
	 * when the bound is reached; the portal waits a little longer so that this answer arrives rather than being cut
	 * off by the wait of the portal.
	 */
	private const CHART_IMAGE_WIDGET_STREAM_TIMEOUT = 95;
	private const CHART_IMAGE_FREE_STREAM_TIMEOUT = 65;

	/**
	 * A refused picture (invalid input, no access, a busy person) is a refusal of the request, not a failure
	 * of the service.
	 */
	private const CHART_IMAGE_REFUSAL_STATUSES = [
		IntegratorResponse::STATUS_BAD_REQUEST,
		IntegratorResponse::STATUS_NO_ACCESS,
		IntegratorResponse::STATUS_NOT_FOUND,
		IntegratorResponse::STATUS_UNPROCESSABLE_ENTITY,
		IntegratorResponse::STATUS_TOO_MANY_REQUESTS,
	];

	/**
	 * A busy person is refused for a moment and the caller repeats: a record per repeat says nothing.
	 */
	private const CHART_IMAGE_SILENT_ERROR_CODES = [
		'CHART_IMAGE_BUSY',
	];

	/**
	 * Timeouts of the permission cache reset. The connection bound is short - the reset carries no data and is
	 * sent from the background job of an ordinary hit, so a person saving a role or a role relation waits out
	 * whatever this call waits out, and an instance that does not answer at all has to cost them seconds.
	 *
	 * The answer bound is deliberately NOT short, and this is the non-obvious half. A slow but successful reset
	 * must not be written down as a failure: the mark then stays pending and the tail agent re-sends it every
	 * retry window for as long as the scan stays slow, so the cost of giving up too early is paid over and over.
	 *
	 * The service bounds each operation of its own and not the call, so the call as a whole has no upper bound
	 * there and this value is the only one there is. Two consequences follow and neither is visible from here.
	 * We give up first, and the service keeps scanning after we do - a repeat then lays a second scan over the
	 * first on the shared cache of the engine. And there is no external number to stay above: the value is
	 * chosen so that an ordinary reset, whose keys number the users of the portal, finishes well inside it. A
	 * call that does not is a malfunction rather than a large portal.
	 */
	private const PERMISSION_CACHE_RESET_SOCKET_TIMEOUT = 5;
	private const PERMISSION_CACHE_RESET_STREAM_TIMEOUT = 30;
	private const TABLES_CACHE_RESET_SOCKET_TIMEOUT = 5;
	private const TABLES_CACHE_RESET_STREAM_TIMEOUT = 30;
	static private self $instance;

	private Sender $sender;
	private IntegratorLogger $logger;

	public static function getInstance(): self
	{
		if (!isset(self::$instance))
		{
			self::$instance = new self();
		}

		return self::$instance;
	}

	protected function createDefaultRequest(string $action): IntegratorRequest
	{
		$statusContainer = new SupersetStatusOptionContainer();

		$registrarMiddleware = new Middleware\Registrar(Registrar::getRegistrar(), $this->logger);
		$domainLinkGateMiddleware = new Middleware\DomainLinkGate($this->logger);
		$request = (new IntegratorRequest($this->sender))
			->setAction($action)
			->addBefore(new Middleware\TariffRestriction())
			->addBefore($registrarMiddleware)
			->addBefore($domainLinkGateMiddleware)
			->addBefore(new Middleware\ReadyGate($statusContainer, $this->logger))
			->addBefore(new Middleware\UserAccess())
			->addBefore(new Middleware\RequiredDatasetSync())
			->addBefore(new Middleware\EntityLinkMapSync())
			->addAfter($registrarMiddleware)
			->addAfter($domainLinkGateMiddleware)
			->addAfter(new Middleware\Logger($this->logger))
			->addAfter(new Middleware\Diagnostics())
			->addAfter(new Middleware\StatusArbiter($this->logger))
		;

		return $request;
	}

	private function createLifecycleRequest(string $action): IntegratorRequest
	{
		$request = $this
			->createDefaultRequest($action)
			->removeBefore(Middleware\TariffRestriction::getMiddlewareId())
			->removeBefore(Middleware\ReadyGate::getMiddlewareId())
			->removeBefore(Middleware\UserAccess::getMiddlewareId())
			->removeBefore(Middleware\RequiredDatasetSync::getMiddlewareId())
			->removeBefore(Middleware\EntityLinkMapSync::getMiddlewareId())
			->addAfter(new Middleware\StatusArbiter($this->logger, arbitrateServiceFailure: false))
		;

		// The registration is refused by the tariff, and the service finds the server of a cloud portal by its account.
		if (!Feature::isBuilderEnabled())
		{
			$request
				->removeBefore(Middleware\Registrar::getMiddlewareId())
				->removeAfter(Middleware\Registrar::getMiddlewareId())
			;
		}

		return $request;
	}

	private static function getDefaultLogger(): IntegratorLogger
	{
		return new IntegratorEventLogger();
	}

	private function __construct()
	{
		$this->sender = new Sender();
		$this->logger = self::getDefaultLogger();
	}

	public function setSender(Sender $sender): void
	{
		$this->sender = $sender;
	}

	// region Service methods

	/**
	 * @inheritDoc
	 */
	public function registerPortal(bool $raiseRebindMode = true): IntegratorResponse
	{
		$response = $this
			->createDefaultRequest(self::PROXY_ACTION_REGISTER_PORTAL)
			->removeBefore(Middleware\ReadyGate::getMiddlewareId())
			->removeBefore(Middleware\DomainLinkGate::getMiddlewareId())
			->removeBefore(Middleware\Registrar::getMiddlewareId())
			->removeBefore(Middleware\UserAccess::getMiddlewareId())
			->removeBefore(Middleware\RequiredDatasetSync::getMiddlewareId())
			->removeAfter(Middleware\DomainLinkGate::getMiddlewareId())
			->removeAfter(Middleware\StatusArbiter::getMiddlewareId())
			->perform()
		;

		$clientId = $response->getData()['portalId'] ?? null;
		$isRebind = (bool)($response->getData()['rebind'] ?? false);
		$generation = (string)($response->getData()['generation'] ?? '');

		if ($raiseRebindMode && $response->hasErrors() && $isRebind)
		{
			Option::set('biconnector', '~superset_rebind_required', 'Y');
		}

		return $response->setData([
			'portalId' => $clientId,
			'rebind' => $isRebind,
			'generation' => $generation,
		]);
	}

	/**
	 * @inheritDoc
	 */
	public function verifyPortal(): IntegratorResponse
	{
		return $this
			->createDefaultRequest(self::PROXY_ACTION_VERIFY_PORTAL)
			->removeBefore(Middleware\ReadyGate::getMiddlewareId())
			->removeBefore(Middleware\DomainLinkGate::getMiddlewareId())
			->removeBefore(Middleware\Registrar::getMiddlewareId())
			->removeBefore(Middleware\UserAccess::getMiddlewareId())
			->removeBefore(Middleware\RequiredDatasetSync::getMiddlewareId())
			->removeAfter(Middleware\DomainLinkGate::getMiddlewareId())
			->removeAfter(Middleware\StatusArbiter::getMiddlewareId())
			->perform()
		;
	}

	/**
	 * @inheritDoc
	 */
	public function getDashboardList(array $ids): IntegratorResponse
	{
		if (empty($ids))
		{
			return new IntegratorResponse(
				status: IntegratorResponse::STATUS_OK,
				data: new Dto\DashboardList(
					dashboards: [],
					commonCount: 0,
				)
			);
		}

		$requestParams = [
			'ids' => $ids,
		];

		$response =
			$this
				->createDefaultRequest(self::PROXY_ACTION_LIST_DASHBOARD)
				->setParams($requestParams)
				->perform()
		;

		return $this->parseDashboardListResponse($response);
	}

	/**
	 * Returns filtered list of dashboards from Superset.
	 *
	 * @param array $filter Proxy filter params. Allowed keys: ids, neqIds, ownedByRequestUser.
	 * @return IntegratorResponse<Dto\DashboardList>
	 */
	public function getDashboardListByFilter(array $filter = []): IntegratorResponse
	{
		$requestFilter = [];
		if (isset($filter['ids']) && is_array($filter['ids']))
		{
			$requestFilter['ids'] = $filter['ids'];
		}

		if (isset($filter['neqIds']) && is_array($filter['neqIds']))
		{
			$requestFilter['neqIds'] = $filter['neqIds'];
		}

		$ownedByRequestUser = !empty($filter['ownedByRequestUser']);
		if ($ownedByRequestUser)
		{
			$requestFilter['ownedByRequestUser'] = true;
		}

		$response =
			$this
				->createDefaultRequest(self::PROXY_ACTION_LIST_DASHBOARD)
				->setParams($requestFilter)
				->perform()
		;

		if ($ownedByRequestUser && !$response->hasErrors() && !$this->isOwnerFilterApplied($response))
		{
			return new IntegratorResponse(
				status: IntegratorResponse::STATUS_NO_ACCESS,
				errors: [new Error('Owner filter of the dashboard list was not applied by the proxy')],
			);
		}

		return $this->parseDashboardListResponse($response);
	}

	/**
	 * @inheritDoc
	 */
	public function getDashboardById(
		int $dashboardId,
		int $streamTimeout = 0,
		bool $arbitrateServiceFailure = true,
	): IntegratorResponse
	{
		$request =
			$this
				->createDashboardDetailRequest($arbitrateServiceFailure)
				->setParams(['id' => $dashboardId])
		;

		if ($streamTimeout > 0)
		{
			$request->setSenderHttpClientParams([
				'streamTimeout' => $streamTimeout,
			]);
		}

		$response = $request->perform();

		if ($response->hasErrors())
		{
			return $response;
		}

		$responseData = $response->getData();
		$dashboardData = $responseData['dashboard'] ?? null;

		$dashboard = null;
		if ($dashboardData)
		{
			$jsonMetadata = $this->decode($dashboardData['json_metadata'] ?? '') ?? [];
			$dateModify = null;
			if (isset($dashboardData['timestamp_modify']))
			{
				$dateModify = DateTime::createFromTimestamp((int)$dashboardData['timestamp_modify']);
			}

			$dashboard = new Dto\Dashboard(
				id: $dashboardData['id'],
				title: $dashboardData['title'],
				url: $dashboardData['url'] ?? '',
				editUrl: $dashboardData['edit_url'] ?? '',
				isEditable: $dashboardData['is_editable'] ?? false,
				published: $dashboardData['published'] ?? true,
				nativeFilterConfig: $jsonMetadata['native_filter_configuration'] ?? [],
				dateModify: $dateModify,
				jsonMetadata: $jsonMetadata,
				positionJson: $dashboardData['position_json'] ?? null,
				jsonMetadataSource: $dashboardData['json_metadata'] ?? null,
			);
		}

		return $response->setData($dashboard);
	}

	/**
	 * @inheritDoc
	 */
	public function getDashboardSourceById(int $dashboardId): IntegratorResponse
	{
		$response = $this
			->createDashboardDetailRequest(arbitrateServiceFailure: false)
			->setParams([
				'id' => $dashboardId,
				'includeChartIds' => true,
			])
			->perform()
		;
		if ($response->hasErrors())
		{
			return $response;
		}

		$dashboardData = $response->getData()['dashboard'] ?? null;
		$chartIds = null;
		if (is_array($dashboardData) && array_key_exists('chart_ids', $dashboardData))
		{
			if (!Dto\DashboardSource::isValidChartIds($dashboardData['chart_ids']))
			{
				return $response
					->setData(null)
					->setStatus(IntegratorResponse::STATUS_SERVER_ERROR)
					->addError(new Error('Invalid dashboard chart membership'))
				;
			}

			$chartIds = $dashboardData['chart_ids'];
		}

		$source = $dashboardData ? new Dto\DashboardSource(
			positionJson: $dashboardData['position_json'] ?? null,
			jsonMetadataSource: $dashboardData['json_metadata'] ?? null,
			published: $dashboardData['published'] ?? true,
			chartIds: $chartIds,
		) : null;

		return $response->setData($source);
	}

	private function createDashboardDetailRequest(bool $arbitrateServiceFailure): IntegratorRequest
	{
		return $this->createArbitratedRequest(self::PROXY_ACTION_DASHBOARD_DETAIL, $arbitrateServiceFailure);
	}

	/**
	 * The arbiter keeps its place at the end of the after-pipeline: it is re-added, not reordered.
	 */
	private function createArbitratedRequest(string $action, bool $arbitrateServiceFailure): IntegratorRequest
	{
		$request = $this->createDefaultRequest($action);
		if (!$arbitrateServiceFailure)
		{
			$request
				->removeBefore(Middleware\EntityLinkMapSync::getMiddlewareId())
				->removeAfter(Middleware\StatusArbiter::getMiddlewareId())
				->addAfter(new Middleware\StatusArbiter($this->logger, arbitrateServiceFailure: false))
			;
		}

		return $request;
	}

	/**
	 * @inheritDoc
	 *
	 * The guest path asks for these credentials without a visit of an employee to refresh the status
	 * first, so the request is gated by the existence of the instance rather than by 'READY': a stale
	 * ERROR or LOAD is decided by the answer of the service.
	 *
	 * @see Middleware\InstanceExistsGate
	 */
	public function getDashboardEmbeddedCredentials(
		int $dashboardId,
		array $rlsRules = [],
		int $expSeconds = 0,
		?Dto\User $user = null,
		?bool $dataExport = null,
		?array $exportContext = null,
		bool $companyStructureFullAccess = false,
		?array $exportRights = null,
	): IntegratorResponse
	{
		$requestParams = [
			'id' => $dashboardId,
		];

		if (!empty($rlsRules))
		{
			$requestParams['rlsRules'] = $rlsRules;
		}

		if ($expSeconds > 0)
		{
			$requestParams['expSeconds'] = $expSeconds;
		}

		if ($exportContext !== null)
		{
			$requestParams['exportContext'] = Json::encode($exportContext);
		}

		if ($exportRights !== null)
		{
			// A separate parameter: a proxy without the rights ignores it instead of refusing the context
			$requestParams['exportRights'] = Json::encode($exportRights);
		}

		$requestParams += self::getCompanyStructureFullAccessParams($companyStructureFullAccess);

		$response =
			$this
				->createDefaultRequest(self::PROXY_ACTION_GET_EMBEDDED_DASHBOARD_CREDENTIALS)
				->replaceBefore(
					Middleware\ReadyGate::getMiddlewareId(),
					new Middleware\InstanceExistsGate(new SupersetStatusOptionContainer(), $this->logger),
				)
				->setParams($requestParams)
				->setUser($user)
				->perform()
		;

		if ($response->hasErrors())
		{
			return $response;
		}

		$credentialsData = $response->getData();
		if ($credentialsData)
		{
			$response->setData(new Dto\DashboardEmbeddedCredentials(
				uuid: $credentialsData['uuid'],
				guestToken: $credentialsData['guest_token'],
				supersetDomain: $credentialsData['domain'],
			));
		}

		return $response;
	}

	/**
	 * @inheritDoc
	 */
	public function getDemoEmbeddedCredentials(string $dashboardCode, string $lang): IntegratorResponse
	{
		$response =
			$this
				->createDefaultRequest(self::PROXY_ACTION_GET_DEMO_EMBEDDED_CREDENTIALS)
				->setParams([
					'reportCode' => $dashboardCode,
					'lang' => $lang,
				])
				->setSenderHttpClientParams([
					'streamTimeout' => self::PROXY_DEMO_STREAM_TIMEOUT,
				])
				->removeBefore(Middleware\TariffRestriction::getMiddlewareId())
				->removeBefore(Middleware\Registrar::getMiddlewareId())
				->removeBefore(Middleware\DomainLinkGate::getMiddlewareId())
				->removeBefore(Middleware\ReadyGate::getMiddlewareId())
				->removeBefore(Middleware\UserAccess::getMiddlewareId())
				->removeBefore(Middleware\RequiredDatasetSync::getMiddlewareId())
				->removeBefore(Middleware\EntityLinkMapSync::getMiddlewareId())
				->removeAfter(Middleware\Registrar::getMiddlewareId())
				->removeAfter(Middleware\DomainLinkGate::getMiddlewareId())
				->removeAfter(Middleware\StatusArbiter::getMiddlewareId())
				->removeAfter(Middleware\Logger::getMiddlewareId())
				->removeAfter(Middleware\Diagnostics::getMiddlewareId())
				->perform()
		;

		if (
			$response->getStatus() === IntegratorResponse::STATUS_TOO_MANY_REQUESTS
			|| $response->hasErrors()
		)
		{
			return $response;
		}

		$credentialsData = $response->getData();
		if (isset($credentialsData['uuid'], $credentialsData['guest_token'], $credentialsData['domain']))
		{
			$response->setData(new Dto\DashboardEmbeddedCredentials(
				uuid: $credentialsData['uuid'],
				guestToken: $credentialsData['guest_token'],
				supersetDomain: $credentialsData['domain'],
			));
		}

		return $response;
	}

	/**
	 * @inheritDoc
	 */
	public function updateUser(Dto\User $user): IntegratorResponse
	{
		$parameters = [
			'first_name' => $user->firstName,
			'last_name' => $user->lastName,
		];

		return
			$this
				->createDefaultRequest(self::PROXY_ACTION_UPDATE_USER)
				->setParams(['fields' => $parameters])
				->setUser($user)
				->perform()
		;
	}

	/**
	 * @inheritDoc
	 */
	public function activateUser(Dto\User $user): IntegratorResponse
	{
		return
			$this
				->createDefaultRequest(self::PROXY_ACTION_USER_ACTIVATE)
				->setUser($user)
				->perform()
		;
	}

	/**
	 * @inheritDoc
	 */
	public function deactivateUser(Dto\User $user): IntegratorResponse
	{
		return
			$this
				->createDefaultRequest(self::PROXY_ACTION_USER_DEACTIVATE)
				->setUser($user)
				->perform()
		;
	}

	/**
	 * @inheritDoc
	 */
	public function setEmptyRole(Dto\User $user): IntegratorResponse
	{
		return
			$this
				->createDefaultRequest(self::PROXY_ACTION_USER_SET_EMPTY_ROLE)
				->setUser($user)
				->perform()
		;
	}

	/**
	 * @inheritDoc
	 */
	public function copyDashboard(int $dashboardId, string $name): IntegratorResponse
	{
		$requestParams = [
			'id' => $dashboardId,
			'name' => $name,
		];

		$response =
			$this
				->createDefaultRequest(self::PROXY_ACTION_COPY_DASHBOARD)
				->setParams($requestParams)
				->perform()
		;

		return $response->setData($response->getData()['dashboard']);
	}

	/**
	 * @inheritDoc
	 */
	public function exportDashboard(int $dashboardId, array $dashboardSettings = []): IntegratorResponse
	{
		$response =
			$this
				->createDefaultRequest(self::PROXY_ACTION_EXPORT_DASHBOARD)
				->setParams(
					[
						'id' => $dashboardId,
						'dashboardSettings' => $dashboardSettings,
					]
				)
				->setSenderHttpClientParams([
					'streamTimeout' => self::PROXY_EXTENDED_STREAM_TIMEOUT,
				])
				->perform()
		;

		if ($response->hasErrors())
		{
			return $response;
		}

		$content = $response->getData()['body'];
		$content = base64_decode($content);
		if ($content <= 0)
		{
			$this->logger->logMethodErrors(
				self::PROXY_ACTION_EXPORT_DASHBOARD,
				'400',
				[
					new Error("File content is empty. DashboardId: $dashboardId"),
				]
			);

			return $response;
		}

		$dashboardRow = SupersetDashboardTable::getRow([
			'select' => ['TITLE'],
			'filter' => [
				'=EXTERNAL_ID' => $dashboardId,
			],
		]);
		$dashboardName = $dashboardRow['TITLE'] ?? 'dashboard';
		$fileName = $dashboardName . '.zip';

		$filePath = \CTempFile::GetFileName(md5(uniqid('bic', true)));
		$file = new IO\File($filePath);
		$contentSize = $file->putContents($content);

		$file = \CFile::MakeFileArray($filePath);
		$file['MODULE_ID'] = 'biconnector';
		$file['name'] = $fileName;
		if (\CFile::CheckFile($file, strExt: 'zip') !== '')
		{
			$this->logger->logMethodErrors(
				self::PROXY_ACTION_EXPORT_DASHBOARD,
				'400',
				[
					new Error("Exported file was not found. DashboardId: $dashboardId"),
				]
			);

			return $response;
		}

		$fileId = \CFile::SaveFile($file, 'biconnector/dashboard_export');
		if ((int)$fileId <= 0)
		{
			$this->logger->logMethodErrors(
				self::PROXY_ACTION_EXPORT_DASHBOARD,
				'400',
				[
					new Error("Exported file was not saved. DashboardId: $dashboardId"),
				]
			);
		}
		$newFile = \CFile::GetByID($fileId)->Fetch();

		$responseData = [
			'filePath' => $newFile['SRC'],
			'contentSize' => $contentSize,
		];

		return $response->setData($responseData);
	}

	/**
	 * @inheritDoc
	 */
	public function deleteDashboard(array $dashboardIds, bool $deleteRelatedEntities = false): IntegratorResponse
	{

		return
			$this
				->createDefaultRequest(self::PROXY_ACTION_DELETE_DASHBOARD)
				->setParams(['ids' => $dashboardIds, 'deleteRelatedEntities' => $deleteRelatedEntities])
				->perform()
		;
	}

	/**
	 * @inheritDoc
	 */
	public function startSuperset(string $biconnectorToken = ''): IntegratorResponse
	{
		$requestParams = ['biconnectorToken' => $biconnectorToken];
		if (ModuleManager::isModuleInstalled('bitrix24'))
		{
			$requestParams['userName'] = Application::getConnection()->getDatabase();
		}

		$region = Application::getInstance()->getLicense()->getRegion();
		if (!empty($region))
		{
			$requestParams['region'] = $region;
		}

		$response =
			$this
				->createDefaultRequest(self::PROXY_ACTION_START_SUPERSET)
				->removeBefore(Middleware\ReadyGate::getMiddlewareId())
				->removeBefore(Middleware\RequiredDatasetSync::getMiddlewareId())
				->setParams($requestParams)
				->perform()
		;

		if ($response->hasErrors())
		{
			return $response;
		}

		$responseData = [
			'token' => $response->getData()['token'],
			'superset_address' => $response->getData()['superset_address'] ?? null,
			'rebind' => (bool)($response->getData()['rebind'] ?? false),
			'generation' => (string)($response->getData()['generation'] ?? ''),
		];

		return $response->setData($responseData);
	}

	/**
	 * @inheritDoc
	 */
	public function freezeSuperset(array $params = []): IntegratorResponse
	{
		return $this->performDestructiveOperation(
			self::PROXY_ACTION_FREEZE_SUPERSET,
			OperationIntentTable::OPERATION_FREEZE,
			self::extractReasonParams($params),
		);
	}

	/**
	 * @inheritDoc
	 */
	public function unfreezeSuperset(array $params = []): IntegratorResponse
	{
		return $this
			->createLifecycleRequest(self::PROXY_ACTION_UNFREEZE_SUPERSET)
			->setParams(self::extractReasonParams($params))
			->perform()
		;
	}

	/**
	 * @inheritDoc
	 */
	public function suspendSuperset(array $params = []): IntegratorResponse
	{
		return $this->performDestructiveOperation(
			self::PROXY_ACTION_SUSPEND_SUPERSET,
			OperationIntentTable::OPERATION_SUSPEND,
			self::extractReasonParams($params),
		);
	}

	/**
	 * @inheritDoc
	 */
	public function resumeSuperset(array $params = []): IntegratorResponse
	{
		return $this
			->createLifecycleRequest(self::PROXY_ACTION_RESUME_SUPERSET)
			->setParams(self::extractReasonParams($params))
			->perform()
		;
	}

	/**
	 * @inheritDoc
	 */
	public function deleteSuperset(): IntegratorResponse
	{
		return $this->performDestructiveOperation(
			self::PROXY_ACTION_DELETE_SUPERSET,
			OperationIntentTable::OPERATION_DELETE,
			[],
		);
	}

	/**
	 * @inheritDoc
	 */
	public function getOperationStatus(string $operationId): IntegratorResponse
	{
		return $this
			->createLifecycleRequest(self::PROXY_ACTION_OPERATION_STATUS)
			->setParams([Sender::FIELD_OPERATION_ID => $operationId])
			->perform()
		;
	}

	private static function extractReasonParams(array $params): array
	{
		return isset($params['reason']) ? ['reason' => $params['reason']] : [];
	}

	private function performDestructiveOperation(
		string $action,
		string $operation,
		array $params,
	): IntegratorResponse
	{
		$generation = ConfigContainer::getConfigContainer()->getServerGeneration();

		$intent = (new OperationIntentService())->create($operation, null, $generation, $params);
		if (!$intent->isSuccess())
		{
			$this->logger->logMethodErrors($action, IntegratorResponse::STATUS_INNER_ERROR, $intent->getErrors());

			return new IntegratorResponse(
				IntegratorResponse::STATUS_INNER_ERROR,
				null,
				$intent->getErrors(),
			);
		}

		$operationId = (string)$intent->getData()[OperationIntentService::FIELD_OPERATION_ID];
		$paramsHash = (string)$intent->getData()[OperationIntentService::FIELD_PARAMS_HASH];

		$response = $this
			->createLifecycleRequest($action)
			->setParams($params + [
				Sender::FIELD_OPERATION_ID => $operationId,
				Sender::FIELD_GENERATION => $generation,
				Sender::FIELD_PARAMS_HASH => $paramsHash,
			])
			->perform()
		;

		$responseData = is_array($response->getData()) ? $response->getData() : [];

		return $response->setData($responseData + [Sender::FIELD_OPERATION_ID => $operationId]);
	}

	/**
	 * @inheritDoc
	 */
	public function changeBiconnectorToken(
		string $biconnectorToken,
		bool $arbitrateInstanceStatus = true,
	): IntegratorResponse
	{
		return
			$this
				->createChangeBiconnectorTokenRequest($arbitrateInstanceStatus)
				->setParams(['biconnectorToken' => $biconnectorToken])
				->perform()
		;
	}

	private function createChangeBiconnectorTokenRequest(bool $arbitrateInstanceStatus): IntegratorRequest
	{
		$request = $this->createDefaultRequest(self::PROXY_ACTION_CHANGE_BI_TOKEN_SUPERSET);
		if (!$arbitrateInstanceStatus)
		{
			$request->removeAfter(Middleware\StatusArbiter::getMiddlewareId());
		}

		return $request;
	}

	/**
	 * @inheritDoc
	 */
	public function clearCache(): IntegratorResponse
	{
		return $this->createDefaultRequest(self::PROXY_ACTION_CLEAR_CACHE)->perform();
	}

	/**
	 * @inheritDoc
	 */
	public function clearPermissionCache(): IntegratorResponse
	{
		return $this
			->createDefaultRequest(self::PROXY_ACTION_CLEAR_PERMISSION_CACHE)
			->removeBefore(Middleware\UserAccess::getMiddlewareId())
			->removeBefore(Middleware\RequiredDatasetSync::getMiddlewareId())
			->setSenderHttpClientParams([
				'socketTimeout' => self::PERMISSION_CACHE_RESET_SOCKET_TIMEOUT,
				'streamTimeout' => self::PERMISSION_CACHE_RESET_STREAM_TIMEOUT,
			])
			->perform()
		;
	}

	public function clearTablesCache(array $tables): IntegratorResponse
	{
		return $this
			->createDefaultRequest(self::PROXY_ACTION_CLEAR_TABLES_CACHE)
			->removeBefore(Middleware\ReadyGate::getMiddlewareId())
			->removeBefore(Middleware\UserAccess::getMiddlewareId())
			->removeBefore(Middleware\RequiredDatasetSync::getMiddlewareId())
			->removeAfter(Middleware\StatusArbiter::getMiddlewareId())
			->setParams(['tables' => array_values($tables)])
			->setSenderHttpClientParams([
				'socketTimeout' => self::TABLES_CACHE_RESET_SOCKET_TIMEOUT,
				'streamTimeout' => self::TABLES_CACHE_RESET_STREAM_TIMEOUT,
			])
			->perform()
		;
	}

	public function setTimezone(string $timezone): IntegratorResponse
	{
		return $this
			->createDefaultRequest(self::PROXY_ACTION_TIMEZONE_SET)
			->setParams(['timezone' => $timezone])
			->perform()
		;
	}

	/**
	 * The map is sent by a background job of an ordinary hit, so a failure of the service must not move
	 * the instance to ERROR. The failure is logged by the caller, which keeps quiet about a missing receiver
	 * sent again every hour, so the request goes without its logger.
	 *
	 * @inheritDoc
	 */
	public function setEntityLinks(string $mapJson): IntegratorResponse
	{
		return $this
			->createArbitratedRequest(self::PROXY_ACTION_ENTITY_LINKS_SET, false)
			->removeBefore(Middleware\UserAccess::getMiddlewareId())
			->removeBefore(Middleware\RequiredDatasetSync::getMiddlewareId())
			->removeAfter(Middleware\Logger::getMiddlewareId())
			->setParams(['map' => $mapJson])
			->perform()
		;
	}

	public function refreshDomainConnection(): IntegratorResponse
	{
		return $this
			->createDefaultRequest(self::PROXY_ACTION_REFRESH_DOMAIN_CONNECTION)
			->removeBefore(Middleware\ReadyGate::getMiddlewareId())
			->removeBefore(Middleware\DomainLinkGate::getMiddlewareId())
			->removeAfter(Middleware\DomainLinkGate::getMiddlewareId())
			->perform()
		;
	}

	/**
	 * @inheritDoc
	 */
	public function createUser(Dto\User $user): IntegratorResponse
	{
		$action = self::PROXY_ACTION_CREATE_USER;
		$parameters = [
			'username' => $user->userName,
			'email' => $user->email,
			'first_name' => $user->firstName,
			'last_name' => $user->lastName,
		];

		return
			$this
				->createDefaultRequest($action)
				->setParams(['fields' => $parameters])
				->removeBefore(Middleware\UserAccess::getMiddlewareId())
				->removeBefore(Middleware\RequiredDatasetSync::getMiddlewareId())
				->perform()
		;
	}

	/**
	 * @inheritDoc
	 */
	public function getLoginUrl(bool $allowStartingInstance = false): IntegratorResponse
	{
		$request = $this->createDefaultRequest(self::PROXY_ACTION_GET_LOGIN_URL);
		if ($allowStartingInstance)
		{
			// The proxy signs the url without calling the instance.
			$request->removeBefore(Middleware\ReadyGate::getMiddlewareId());
		}

		$params = [];
		$exportRights = (new ExportRightsService())->getForCurrentUser();
		if ($exportRights !== null)
		{
			$params['exportRights'] = Json::encode($exportRights);
		}

		$userId = (int)CurrentUser::get()->getId();
		if ($userId > 0)
		{
			// An account that keeps a login of the old format is moved to this one before the sign-in.
			// A proxy of an earlier version does not know the parameter and ignores it.
			$params['employeeLogin'] = SupersetUserLogin::getLogin($userId);
		}

		if ($params)
		{
			$request->setParams($params);
		}

		return $request->perform();
	}

	/**
	 * @inheritDoc
	 */
	public function importDashboard(
		string $filePath,
		string $appCode,
		string $type = '',
		bool $forceImportDatasets = false,
	): IntegratorResponse
	{

		return
			$this
				->createDefaultRequest(self::PROXY_ACTION_IMPORT_DASHBOARD)
				->setParams([
					'filePath' => $filePath,
					'currency' => CultureFormatter::getPortalCurrencySymbol(),
					'langCode' => CultureFormatter::getLanguageCode(),
					'appCode' => $appCode,
					'requiresSubscription' => $type === SupersetDashboardTable::DASHBOARD_TYPE_MARKET,
					'forceImportDatasets' => $forceImportDatasets,
				])
				->setSenderHttpClientParams([
					'streamTimeout' => self::PROXY_EXTENDED_STREAM_TIMEOUT,
				])
				->removeAfter(Middleware\StatusArbiter::getMiddlewareId())
				->setMultipart(true)
				->perform()
		;
	}

	/**
	 * @inheritDoc
	 */
	public function createEmptyDashboard(array $fields): IntegratorResponse
	{
		$fields['published'] = false;

		return
			$this
				->createDefaultRequest(self::PROXY_ACTION_CREATE_EMPTY_DASHBOARD)
				->setParams(['fields' => $fields])
				->perform()
		;
	}

	/**
	 * @inheritDoc
	 */
	public function setDashboardOwner(int $dashboardId, Dto\User $user): IntegratorResponse
	{
		return
			$this
				->createDefaultRequest(self::PROXY_ACTION_SET_DASHBOARD_OWNER)
				->setParams(['id' => $dashboardId])
				->setUser($user)
				->perform()
		;
	}

	/**
	 * @inheritDoc
	 */
	public function syncProfile(Dto\User $user, array $data): IntegratorResponse
	{
		$dashboards = SupersetDashboardTable::getList([
			'select' => ['EXTERNAL_ID'],
			'filter' => [
				'=STATUS' => SupersetDashboard::getActiveDashboardStatuses(),
				'=TYPE' => SupersetDashboardTable::DASHBOARD_TYPE_CUSTOM,
			],
			'cache' => ['ttl' => 3600],
		])->fetchAll();

		$parameters = [
			'role' => $data['role'],
			'dashboardIdList' => $data['dashboardIdList'],
			'dashboardAllIdList' => array_map('intval', array_column($dashboards, 'EXTERNAL_ID')),
		];

		return
			$this
				->createDefaultRequest(self::PROXY_ACTION_USER_SYNC_PROFILE)
				->setParams(['fields' => $parameters])
				->setUser($user)
				->perform()
		;
	}


	/**
	 * @inheritDoc
	 */
	public function updateDashboard(int $dashboardId, array $editedFields): IntegratorResponse
	{
		$response =
			$this
				->createDefaultRequest(self::PROXY_ACTION_UPDATE_DASHBOARD)
				->setParams([
					'id' => $dashboardId,
					'fields' => $editedFields,
				])
				->perform()
		;

		if ($response->hasErrors())
		{
			return $response;
		}

		$resultData = $response->getData();
		if (isset($resultData['changed_fields']))
		{
			$response->setData($resultData['changed_fields']);
		}
		else
		{
			$keys = [];
			foreach ($editedFields as $key => $val)
			{
				$keys[] = htmlspecialcharsbx($key);
			}

			$keys = implode(', ', $keys);
			$error = new Error("Update dashboard returns empty 'changed_fields'. Try to change: {$keys}");

			$this->logger->logMethodErrors(
				self::PROXY_ACTION_UPDATE_DASHBOARD,
				$response->getStatus(),
				[$error]
			);

			$response->addError($error);
		}

		return $response;
	}

	/**
	 * @inheritDoc
	 */
	public function getChartList(array $ids): IntegratorResponse
	{
		if (empty($ids))
		{
			return new IntegratorResponse(
				status: IntegratorResponse::STATUS_OK,
				data: [],
			);
		}

		$requestParams = [
			'ids' => $ids,
		];

		$response =
			$this
				->createDefaultRequest(self::PROXY_ACTION_LIST_CHART)
				->setParams($requestParams)
				->perform()
		;

		if ($response->hasErrors())
		{
			return $response;
		}

		$resultData = $response->getData();

		return $response->setData($resultData['charts'] ?? []);
	}

	/**
	 * @inheritDoc
	 */
	public function getDatasetList(array $ids): IntegratorResponse
	{
		if (empty($ids))
		{
			return new IntegratorResponse(
				status: IntegratorResponse::STATUS_OK,
				data: [],
			);
		}

		$requestParams = [
			'ids' => $ids,
		];

		$response =
			$this
				->createDefaultRequest(self::PROXY_ACTION_LIST_DATASET)
				->setParams($requestParams)
				->perform()
		;

		if ($response->hasErrors())
		{
			return $response;
		}

		$resultData = $response->getData();

		return $response->setData($resultData['datasets'] ?? []);
	}

	/**
	 * @inheritDoc
	 */
	public function getPhysicalDatasetList(): IntegratorResponse
	{
		$response =
			$this
				->createDefaultRequest(self::PROXY_ACTION_LIST_PHYSICAL_DATASET)
				->removeBefore(Middleware\UserAccess::getMiddlewareId())
				->removeBefore(Middleware\RequiredDatasetSync::getMiddlewareId())
				->perform()
		;

		if ($response->hasErrors())
		{
			return $response;
		}

		$resultData = $response->getData();

		return $response->setData($resultData['datasets'] ?? []);
	}

	/**
	 * @inheritDoc
	 */
	public function getDatasetById(int $id, ?User $user = null): IntegratorResponse
	{
		$requestParams = [
			'id' => $id,
		];

		$request = $this->createDefaultRequest(self::PROXY_ACTION_GET_DATASET);
		if ($user !== null)
		{
			$requestParams += $this->getActAsParams();
			$request->setUser($user);
		}

		return $request->setParams($requestParams)->perform();
	}

	/**
	 * @inheritDoc
	 */
	public function getDatasetByName(string $name): IntegratorResponse
	{
		$requestParams = [
			'name' => $name,
		];

		return
			$this
				->createDefaultRequest(self::PROXY_ACTION_GET_DATASET_BY_NAME)
				->setParams($requestParams)
				->perform()
			;
	}

	/**
	 * @inheritDoc
	 */
	public function listDatasets(
		?User $user,
		array $ids = [],
		array $neqIds = [],
		?int $page = null,
		?int $pageSize = null
	): IntegratorResponse
	{
		if ($user === null && $this->isActAsEnabled())
		{
			return self::personRequiredResponse();
		}

		$requestParams = [];
		if (!empty($ids))
		{
			$requestParams['ids'] = array_values(array_map('intval', $ids));
		}
		if (!empty($neqIds))
		{
			$requestParams['neqIds'] = array_values(array_map('intval', $neqIds));
		}
		if ($page !== null)
		{
			$requestParams['page'] = $page;
		}
		if ($pageSize !== null)
		{
			$requestParams['pageSize'] = $pageSize;
		}

		$requestParams += $this->getActAsParams();

		$response =
			$this
				->createDefaultRequest(self::PROXY_ACTION_LIST_DATASET)
				->setUser($user)
				->setParams($requestParams)
				->perform()
		;

		if ($response->hasErrors())
		{
			return $response;
		}

		$resultData = $response->getData();

		// Bounded mode keeps the full {datasets, count} envelope so the caller can
		// read the total; legacy mode returns a flat array for the by-ids /
		// idempotency callers that iterate the list directly.
		if ($pageSize !== null)
		{
			return $response->setData(is_array($resultData) ? $resultData : []);
		}

		return $response->setData($resultData['datasets'] ?? []);
	}

	/**
	 * @inheritDoc
	 */
	public function createDataset(array $fields): IntegratorResponse
	{
		$parameters = [
			'name' => $fields['name'],
		];

		return
			$this
				->createDefaultRequest(self::PROXY_ACTION_CREATE_DATASET)
				->removeBefore(Middleware\ReadyGate::getMiddlewareId())
				->removeAfter(Middleware\StatusArbiter::getMiddlewareId())
				->setParams(['fields' => $parameters])
				->perform()
			;
	}

	/**
	 * @inheritDoc
	 */
	public function createVirtualDataset(
		User $user,
		string $datasetName,
		string $sourceTable,
		array $columns,
		?string $sourceSchema = null,
	): IntegratorResponse
	{
		$parameters = [
			'datasetName' => $datasetName,
			'sourceTable' => $sourceTable,
			'columns' => array_values($columns),
		];
		if ($sourceSchema !== null && $sourceSchema !== '')
		{
			$parameters['sourceSchema'] = $sourceSchema;
		}

		return
			$this
				->createDefaultRequest(self::PROXY_ACTION_CREATE_VIRTUAL_DATASET)
				->removeBefore(Middleware\ReadyGate::getMiddlewareId())
				->removeAfter(Middleware\StatusArbiter::getMiddlewareId())
				->setUser($user)
				->setParams($parameters + $this->getActAsParams())
				->perform()
			;
	}

	/**
	 * @inheritDoc
	 */
	public function createDatasetFromSql(User $user, string $datasetName, string $sql): IntegratorResponse
	{
		$parameters = [
			'datasetName' => $datasetName,
			'sql' => $sql,
		];

		return
			$this
				->createDefaultRequest(self::PROXY_ACTION_CREATE_DATASET_FROM_SQL)
				->removeBefore(Middleware\ReadyGate::getMiddlewareId())
				->removeAfter(Middleware\StatusArbiter::getMiddlewareId())
				->setUser($user)
				->setParams($parameters + $this->getActAsParams())
				->perform()
			;
	}

	/**
	 * @inheritDoc
	 */
	public function executeSql(
		string $sql,
		?int $limit = null,
		?SqlExecutionContext $context = null,
	): IntegratorResponse
	{
		$params = ['sql' => $sql];
		if ($limit !== null)
		{
			$params['limit'] = $limit;
		}

		// The person is required in either mode: they key the limiter and the audit.
		$request = $this->createDefaultRequest(self::PROXY_ACTION_SQLLAB_EXECUTE);
		if ($context !== null)
		{
			$request->setUser($context->user);
			$params += $this->getActAsParams();
		}

		$response =
			$request
				->setParams($params)
				->setSenderHttpClientParams([
					'streamTimeout' => self::PROXY_EXTENDED_STREAM_TIMEOUT,
				])
				->perform()
		;

		if ($response->hasErrors())
		{
			return $response;
		}

		return $response->setData($response->getData() ?? []);
	}

	/**
	 * @inheritDoc
	 */
	public function listTables(?User $user, ?string $schema = null): IntegratorResponse
	{
		if ($user === null && $this->isActAsEnabled())
		{
			return self::personRequiredResponse();
		}

		$params = [];
		if ($schema !== null && $schema !== '')
		{
			$params['schema'] = $schema;
		}

		$response =
			$this
				->createDefaultRequest(self::PROXY_ACTION_LIST_TABLES)
				->setUser($user)
				->setParams($params + $this->getActAsParams())
				->perform()
		;

		if ($response->hasErrors())
		{
			return $response;
		}

		return $response->setData($response->getData() ?? []);
	}

	/**
	 * @inheritDoc
	 */
	public function getTableMetadata(?User $user, string $tableName, ?string $schema = null): IntegratorResponse
	{
		if ($user === null && $this->isActAsEnabled())
		{
			return self::personRequiredResponse();
		}

		$params = [
			'name' => $tableName,
		];
		if ($schema !== null && $schema !== '')
		{
			$params['schema'] = $schema;
		}

		$response =
			$this
				->createDefaultRequest(self::PROXY_ACTION_GET_TABLE_METADATA)
				->setUser($user)
				->setParams($params + $this->getActAsParams())
				->perform()
		;

		if ($response->hasErrors())
		{
			return $response;
		}

		return $response->setData($response->getData() ?? []);
	}

	/**
	 * @inheritDoc
	 */
	public function getDatasetUpdateCapabilities(): IntegratorResponse
	{
		$response = $this->createDefaultRequest('/dataset/getUpdateVersion')
			->removeBefore(Middleware\ReadyGate::getMiddlewareId())
			->removeAfter(Middleware\StatusArbiter::getMiddlewareId())
			->perform();
		$version = $response->getData()['moduleVersion'] ?? null;
		if (
			$response->hasErrors() || $response->getStatus() !== IntegratorResponse::STATUS_OK
			|| !is_string($version) || !preg_match('/^[0-9]+\.[0-9]+\.[0-9]+$/D', $version)
			|| version_compare($version, self::SQL_UPDATE_PROXY_VERSION, '<')
		)
		{
			return new IntegratorResponse(
				IntegratorResponse::STATUS_INNER_ERROR,
				null,
				[new Error(ActAsFailure::SQL_UPDATE_PROXY_MESSAGE, ActAsFailure::SQL_UPDATE_PROXY_UNSUPPORTED)],
			);
		}

		return $response;
	}

	public function updateDataset(int $id, array $fields, ?User $user = null): IntegratorResponse
	{
		$requiresActAs = isset($fields['sql']) || array_key_exists('restore_columns', $fields);
		if ($requiresActAs && $user === null && $this->isActAsEnabled())
		{
			return self::personRequiredResponse();
		}
		if ($requiresActAs || isset($fields['new_table_name']))
		{
			$version = $this->createDefaultRequest('/dataset/getUpdateVersion')
				->removeBefore(Middleware\ReadyGate::getMiddlewareId())
				->removeAfter(Middleware\StatusArbiter::getMiddlewareId())
				->setUser($user)
				->perform();
			$moduleVersion = $version->getData()['moduleVersion'] ?? null;
			if (
				$version->hasErrors() || $version->getStatus() !== IntegratorResponse::STATUS_OK
				|| !is_string($moduleVersion) || !preg_match('/^[0-9]+\.[0-9]+\.[0-9]+$/D', $moduleVersion)
				|| version_compare($moduleVersion, self::SQL_UPDATE_PROXY_VERSION, '<')
			)
			{
				return new IntegratorResponse(
					IntegratorResponse::STATUS_INNER_ERROR,
					null,
					[new Error(ActAsFailure::SQL_UPDATE_PROXY_MESSAGE, ActAsFailure::SQL_UPDATE_PROXY_UNSUPPORTED)],
				);
			}
		}
		$parameters = [];

		if (array_key_exists('restore_columns', $fields))
		{
			$parameters['restore_columns'] = $fields['restore_columns'];
		}

		if (isset($fields['table_name']))
		{
			$parameters['table_name'] = $fields['table_name'];
		}

		if (isset($fields['columns']))
		{
			$parameters['columns'] = $fields['columns'];
		}

		if (isset($fields['description']))
		{
			$parameters['description'] = $fields['description'];
		}

		if (isset($fields['verbose_name']))
		{
			$parameters['verbose_name'] = $fields['verbose_name'];
		}

		if (isset($fields['sql']))
		{
			$parameters['sql'] = $fields['sql'];
		}

		if (isset($fields['new_table_name']))
		{
			$parameters['new_table_name'] = $fields['new_table_name'];
		}

		return
			$this
				->createDefaultRequest(self::PROXY_ACTION_UPDATE_DATASET)
				->removeBefore(Middleware\ReadyGate::getMiddlewareId())
				->removeAfter(Middleware\StatusArbiter::getMiddlewareId())
				->setUser($user)
				->setParams([
					'id' => $id,
					'fields' => $parameters,
				] + ($requiresActAs ? $this->getActAsParams() : []))
				->perform()
			;
	}

	/**
	 * @inheritDoc
	 */
	public function deleteDataset(int $id): IntegratorResponse
	{
		$parameters = [
			'id' => $id,
		];

		return
			$this
				->createDefaultRequest(self::PROXY_ACTION_DELETE_DATASET)
				->removeBefore(Middleware\ReadyGate::getMiddlewareId())
				->removeAfter(Middleware\StatusArbiter::getMiddlewareId())
				->setParams($parameters)
				->perform()
			;
	}

	/**
	 * @inheritDoc
	 */
	public function getDatasetUrl(int $id): IntegratorResponse
	{
		$parameters = [
			'id' => $id,
		];

		return
			$this
				->createDefaultRequest(self::PROXY_ACTION_GET_DATASET_URL)
				->setParams($parameters)
				->perform()
			;
	}

	/**
	 * @inheritDoc
	 */
	public function getDatasetCreateUrl(string $datasetName, bool $isVirtual = false): IntegratorResponse
	{
		$parameters = [
			'datasetName' => $datasetName,
			'isVirtual' => $isVirtual,
		];

		return
			$this
				->createDefaultRequest(self::PROXY_ACTION_GET_DATASET_CREATE_URL)
				->setParams($parameters)
				->perform()
			;
	}

	/**
	 * @inheritDoc
	 */
	public function getUnusedElements(array $params): IntegratorResponse
	{
		$parameters = [
			'ormParams' => [
				'page' => $params['page'] ?? 0,
				'pageSize' => $params['pageSize'] ?? 20,
				'order' => $params['order'] ?? null,
				'filter' => $params['filter'] ?? null,
			],
		];

		return
			$this
				->createDefaultRequest(self::PROXY_ACTION_GET_UNUSED_ELEMENTS)
				->setParams($parameters)
				->perform()
		;
	}

	/**
	 * @inheritDoc
	 */
	public function deleteUnusedElements(array $elements): IntegratorResponse
	{
		$parameters = [
			'elements' => $elements,
		];

		return
			$this
				->createDefaultRequest(self::PROXY_ACTION_DELETE_UNUSED_ELEMENTS)
				->setParams($parameters)
				->perform()
		;
	}

	/**
	 * @inheritDoc
	 */
	public function getDashboardDatasets(int $dashboardId): IntegratorResponse
	{
		$parameters = [
			'id' => $dashboardId,
		];

		return
			$this
				->createDefaultRequest(self::PROXY_ACTION_GET_DASHBOARD_DATASETS)
				->setParams($parameters)
				->perform()
			;
	}

	/**
	 * @inheritDoc
	 */
	public function getDatasetListByTableName(string $tableName): IntegratorResponse
	{
		if (empty($tableName))
		{
			return new IntegratorResponse(
				status: IntegratorResponse::STATUS_OK,
				data: []
			);
		}

		$requestParams = [
			'tableName' => $tableName,
		];

		$response =
			$this
				->createDefaultRequest(self::PROXY_ACTION_LIST_DATASET_BY_TABLE_NAME)
				->setParams($requestParams)
				->perform()
		;

		if ($response->hasErrors())
		{
			return $response;
		}

		$resultData = $response->getData();

		return $response->setData($resultData['datasets'] ?? []);
	}

	/**
	 * @inheritDoc
	 */
	public function getDashboardReusedObjects(array $dashboardIds): IntegratorResponse
	{
		return $this
			->createDefaultRequest(self::PROXY_ACTION_GET_DASHBOARD_REUSED_OBJECTS)
			->setParams(['dashboardIds' => $dashboardIds])
			->removeBefore(Middleware\UserAccess::getMiddlewareId())
			->perform()
		;
	}

	/**
	 * @inheritDoc
	 */
	public function getDashboardOverview(
		?User $user,
		bool $companyStructureFullAccess,
		int $dashboardId,
		array $appliedFilters = [],
		array $urlParams = [],
		int $streamTimeout = 60 * 5,
		array $chartIds = [],
		array $sort = [],
		?int $limit = null,
		int $offset = 0,
		bool $arbitrateServiceFailure = true,
	): IntegratorResponse
	{
		if ($user === null && $this->isActAsEnabled())
		{
			return self::personRequiredResponse();
		}

		$params = ['id' => $dashboardId];
		if (!empty($appliedFilters))
		{
			$params['appliedFilters'] = $appliedFilters;
		}
		if (!empty($urlParams))
		{
			$params['urlParams'] = $urlParams;
		}
		if (!empty($chartIds))
		{
			$params['chartIds'] = array_values(array_map('intval', $chartIds));
			if (!empty($sort))
			{
				$params['sort'] = $sort;
			}
			if ($limit !== null)
			{
				$params['limit'] = $limit;
			}
			if ($offset > 0)
			{
				$params['offset'] = $offset;
			}
		}

		return $this
			->createArbitratedRequest(self::PROXY_ACTION_GET_DASHBOARD_OVERVIEW, $arbitrateServiceFailure)
			->setUser($user)
			->setParams(
				$params
				+ $this->getActAsParams()
				+ self::getCompanyStructureFullAccessParams($companyStructureFullAccess)
			)
			->setSenderHttpClientParams([
				'streamTimeout' => $streamTimeout,
			])
			->perform()
		;
	}

	public function getFilterValues(
		?User $user,
		bool $companyStructureFullAccess,
		int $dashboardId,
		string $filterColumn,
		array $appliedFilters = [],
		array $urlParams = [],
		?string $search = null,
		?int $limit = null,
		int $streamTimeout = 60,
		bool $arbitrateServiceFailure = true,
	): IntegratorResponse
	{
		if ($user === null && $this->isActAsEnabled())
		{
			return self::personRequiredResponse();
		}

		$params = [
			'id' => $dashboardId,
			'filterColumn' => $filterColumn,
		];
		if (!empty($appliedFilters))
		{
			$params['appliedFilters'] = $appliedFilters;
		}
		if (!empty($urlParams))
		{
			$params['urlParams'] = $urlParams;
		}
		if ($search !== null && $search !== '')
		{
			$params['search'] = $search;
		}
		if ($limit !== null)
		{
			$params['limit'] = $limit;
		}

		return $this
			->createArbitratedRequest(self::PROXY_ACTION_GET_FILTER_VALUES, $arbitrateServiceFailure)
			->setUser($user)
			->setParams(
				$params
				+ $this->getActAsParams()
				+ self::getCompanyStructureFullAccessParams($companyStructureFullAccess)
			)
			->setSenderHttpClientParams([
				'streamTimeout' => $streamTimeout,
			])
			->perform()
		;
	}

	/**
	 * @inheritDoc
	 */
	public function getDashboardChartImage(
		?User $user,
		int $dashboardId,
		int $chartId,
		array $params = [],
	): IntegratorResponse
	{
		return $this->requestChartImage(
			$user,
			self::PROXY_ACTION_CHART_IMAGE_WIDGET,
			[
				'dashboardId' => $dashboardId,
				'chartId' => $chartId,
				'params' => $params,
			],
			self::CHART_IMAGE_WIDGET_STREAM_TIMEOUT,
		);
	}

	/**
	 * @inheritDoc
	 */
	public function getFreeChartImage(?User $user, array $chart, array $view = []): IntegratorResponse
	{
		return $this->requestChartImage(
			$user,
			self::PROXY_ACTION_CHART_IMAGE_FREE,
			[
				'chart' => $chart,
				'view' => $view,
			],
			self::CHART_IMAGE_FREE_STREAM_TIMEOUT,
		);
	}

	/**
	 * A failed picture concerns that picture only, so a render failure or the time limit of the proxy does not
	 * move the instance to ERROR; a frozen answer still moves it to LOAD.
	 *
	 * @return IntegratorResponse<Dto\ChartImage>
	 */
	private function requestChartImage(
		?User $user,
		string $action,
		array $params,
		int $streamTimeout,
	): IntegratorResponse
	{
		if ($user === null && $this->isActAsEnabled())
		{
			return self::personRequiredResponse();
		}

		$journal = new Middleware\Logger(
			$this->logger,
			self::CHART_IMAGE_REFUSAL_STATUSES,
			self::CHART_IMAGE_SILENT_ERROR_CODES,
		);
		$request = $this
			->createArbitratedRequest($action, false)
			->addAfter($journal)
			->setUser($user)
			->setParams($params + $this->getActAsParams())
			->setSenderHttpClientParams([
				'streamTimeout' => $streamTimeout,
			])
		;
		$response = $request->perform();

		if ($response->hasErrors())
		{
			return $response;
		}

		// The errors below are found after the response middleware, so they are journaled here,
		// the way the self-hosted integrator journals them.
		if ($response->getStatus() !== IntegratorResponse::STATUS_OK)
		{
			// A balancer answers 502 or 504 with no body: the status is kept and the answer is given an error.
			$response->addError(new Error('Got unsuccessful status from proxy-service'));
			// A service failure without errors is already journaled by StatusArbiter.
			if (!self::isServiceFailureStatus($response->getStatus()))
			{
				$journal->afterRequest($request, $response);
			}

			return $response;
		}

		$image = Dto\ChartImage::tryFromData($response->getData());
		if ($image === null)
		{
			$invalid = new IntegratorResponse(
				status: IntegratorResponse::STATUS_SERVER_ERROR,
				errors: [new Error('Invalid chart image response')],
			);
			$journal->afterRequest($request, $invalid);

			return $invalid;
		}

		return $response->setData($image);
	}

	private static function isServiceFailureStatus(int $status): bool
	{
		return $status >= 500 && $status < 600;
	}

	/**
	 * Whether a read of the AI tools runs in Superset as the person it is made for. Only the table permission
	 * axis needs it; without the axis the proxy reads under the service account, as before act-as.
	 * Decided on every call, nothing is kept.
	 */
	protected function isActAsEnabled(): bool
	{
		return Feature::isTablePermissionsEnabled();
	}

	/**
	 * The flag asking the proxy to run the read as the person who signs the request; absent without act-as,
	 * so a proxy that does not know the flag reads as before.
	 */
	private function getActAsParams(): array
	{
		return $this->isActAsEnabled() ? [self::ACT_AS_PARAM => true] : [];
	}

	private static function getCompanyStructureFullAccessParams(bool $companyStructureFullAccess): array
	{
		return $companyStructureFullAccess ? [self::COMPANY_STRUCTURE_FULL_ACCESS_PARAM => true] : [];
	}

	/**
	 * A read the table permission axis makes as the person, asked for no person: refused here rather than
	 * signed as the administrator.
	 */
	private static function personRequiredResponse(): IntegratorResponse
	{
		return new IntegratorResponse(
			status: IntegratorResponse::STATUS_NO_ACCESS,
			errors: [new Error('Current superset user not found', IntegratorResponse::STATUS_NO_ACCESS)],
		);
	}


	/**
	 * Inits a server-side scenario to create or update required system datasets (e.g., for filters).
	 *
	 * @param array $tables
	 * @return IntegratorResponse
	 */
	public function initRequiredDataset(array $tables = []): IntegratorResponse
	{
		return
			$this
				->createDefaultRequest(self::PROXY_ACTION_DATASET_INIT_REQUIRED_DATASET)
				->setParams(['tables' => $tables])
				->removeBefore(Middleware\UserAccess::getMiddlewareId())
				->removeBefore(Middleware\RequiredDatasetSync::getMiddlewareId())
				->removeAfter(Middleware\StatusArbiter::getMiddlewareId())
				->perform()
		;
	}

	/**
	 * @inheritDoc
	 */
	public function setExpirationDate(
		?Date $date,
		int $socketTimeout = 0,
		int $streamTimeout = 0,
		bool $detectFrozenInstance = false,
	): IntegratorResponse
	{
		$parameters = [
			'timestamp' => self::normalizeExpirationTimestamp($date),
		];

		if ($detectFrozenInstance)
		{
			// A frozen answer moves the portal to LOAD; a failure of the service leaves it as it is.
			$request = $this->createArbitratedRequest(self::PROXY_ACTION_SET_SUBSCRIPTION_EXPIRATION, false);
		}
		else
		{
			$request = $this
				->createDefaultRequest(self::PROXY_ACTION_SET_SUBSCRIPTION_EXPIRATION)
				->removeAfter(Middleware\StatusArbiter::getMiddlewareId())
			;
		}

		$request
			->removeBefore(Middleware\ReadyGate::getMiddlewareId())
			// One date for the whole portal: no user to prepare, and the own requests of these two
			// would take the single-use timeouts of this one.
			->removeBefore(Middleware\UserAccess::getMiddlewareId())
			->removeBefore(Middleware\RequiredDatasetSync::getMiddlewareId())
			->setParams($parameters)
		;

		$httpClientParams = array_filter([
			'socketTimeout' => $socketTimeout,
			'streamTimeout' => $streamTimeout,
		]);
		if ($httpClientParams)
		{
			$request->setSenderHttpClientParams($httpClientParams);
		}

		return $request->perform();
	}

	/**
	 * @inheritDoc
	 */
	public function syncMarketDashboards(array $marketDashboardsIdList): IntegratorResponse
	{
		$parameters = [
			'dashboards' => $marketDashboardsIdList,
		];

		return
			$this
				->createDefaultRequest(self::PROXY_ACTION_SET_SUBSCRIPTION_REQUIRE)
				->removeBefore(Middleware\ReadyGate::getMiddlewareId())
				->removeAfter(Middleware\StatusArbiter::getMiddlewareId())
				->setParams($parameters)
				->perform()
			;
	}

	/**
	 * @inheritDoc
	 */
	public function listCharts(
		?User $user,
		array $ids = [],
		?string $nameFilter = null,
		?int $page = null,
		?int $pageSize = null,
		bool $useServiceAccount = false,
		?int $datasetId = null,
	): IntegratorResponse
	{
		if ($user === null && !$useServiceAccount && $this->isActAsEnabled())
		{
			return self::personRequiredResponse();
		}

		$requestParams = [];
		if (!empty($ids))
		{
			$requestParams['ids'] = array_values(array_map('intval', $ids));
		}
		if ($nameFilter !== null && $nameFilter !== '')
		{
			$requestParams['nameFilter'] = $nameFilter;
		}
		if ($page !== null)
		{
			$requestParams['page'] = $page;
		}
		if ($pageSize !== null)
		{
			$requestParams['pageSize'] = $pageSize;
		}

		if ($datasetId !== null)
		{
			$requestParams['datasetId'] = $datasetId;
		}

		if (!$useServiceAccount)
		{
			$requestParams += $this->getActAsParams();
		}

		$response =
			$this
				->createDefaultRequest(self::PROXY_ACTION_LIST_CHART)
				->setUser($user)
				->setParams($requestParams)
				->perform()
		;

		if ($response->hasErrors())
		{
			return $response;
		}

		$resultData = $response->getData();

		return $response->setData($resultData ?? []);
	}

	/**
	 * @inheritDoc
	 */
	public function getChartById(
		int $id,
		?User $user = null,
		int $streamTimeout = 0,
		bool $arbitrateServiceFailure = true,
	): IntegratorResponse
	{
		$requestParams = ['id' => $id];
		$request = $this->createArbitratedRequest(self::PROXY_ACTION_GET_CHART, $arbitrateServiceFailure);
		if ($streamTimeout > 0)
		{
			$request->setSenderHttpClientParams(['streamTimeout' => $streamTimeout], deferUntilDispatch: true);
		}
		if ($user !== null)
		{
			$requestParams += $this->getActAsParams();
			$request->setUser($user);
		}

		return $request->setParams($requestParams)->perform();
	}

	/**
	 * @inheritDoc
	 */
	public function createChart(array $payload, ?User $user = null): IntegratorResponse
	{
		if ($user !== null)
		{
			unset($payload['owners']);
		}

		return
			$this
				->createDefaultRequest(self::PROXY_ACTION_CREATE_CHART)
				->removeBefore(Middleware\ReadyGate::getMiddlewareId())
				->removeAfter(Middleware\StatusArbiter::getMiddlewareId())
				->setUser($user)
				->setParams(['payload' => $payload])
				->perform()
			;
	}

	/**
	 * @inheritDoc
	 */
	public function updateChart(int $id, array $fields): IntegratorResponse
	{
		return
			$this
				->createDefaultRequest(self::PROXY_ACTION_UPDATE_CHART)
				->removeBefore(Middleware\ReadyGate::getMiddlewareId())
				->removeAfter(Middleware\StatusArbiter::getMiddlewareId())
				->setParams([
					'id' => $id,
					'fields' => $fields,
				])
				->perform()
			;
	}

	/**
	 * @inheritDoc
	 */
	public function deleteChart(int $id): IntegratorResponse
	{
		return
			$this
				->createDefaultRequest(self::PROXY_ACTION_DELETE_CHART)
				->removeBefore(Middleware\ReadyGate::getMiddlewareId())
				->removeAfter(Middleware\StatusArbiter::getMiddlewareId())
				->setParams(['id' => $id])
				->perform()
			;
	}

	// endregion

	// region Self-hosted license

	/**
	 * @inheritDoc
	 *
	 * A cloud portal cannot own the self-hosted license extension, so the call is refused locally and no
	 * request is sent to the proxy.
	 */
	public function setSelfHostedLicenseExpiration(?DateTime $date): IntegratorResponse
	{
		$response = new IntegratorResponse(status: IntegratorResponse::STATUS_INNER_ERROR);
		$response->addError(
			new Error(
				'Self-hosted license expiration is not applicable to a cloud portal.',
				'selfhosted_license_not_applicable',
			)
		);

		return $response;
	}

	public function setBoxLicenseExpiration(?DateTime $date): IntegratorResponse
	{
		$response = new IntegratorResponse(status: IntegratorResponse::STATUS_INNER_ERROR);
		$response->addError(
			new Error(
				'Box license expiration is not applicable to a cloud portal.',
				'box_license_not_applicable',
			)
		);

		return $response;
	}

	/**
	 * A cloud portal has no local mode to allow or refuse, so the call is refused locally and no request is sent
	 * to the proxy.
	 */
	public function setSelfHostedEditionVerdict(bool $isAllowed): IntegratorResponse
	{
		$response = new IntegratorResponse(status: IntegratorResponse::STATUS_INNER_ERROR);
		$response->addError(
			new Error(
				'Self-hosted edition verdict is not applicable to a cloud portal.',
				'selfhosted_edition_verdict_not_applicable',
			)
		);

		return $response;
	}

	/**
	 * @inheritDoc
	 *
	 * A cloud portal has no instance of its own to reset, so the call is refused locally and no request is sent to
	 * the proxy. The refusal is what keeps the reset from being asked after the mode has changed: at that moment the
	 * factory answers with this integrator, and a refusal reads as "not reset".
	 */
	public function resetSelfHostedLicense(): IntegratorResponse
	{
		$response = new IntegratorResponse(status: IntegratorResponse::STATUS_INNER_ERROR);
		$response->addError(
			new Error(
				'Self-hosted license reset is not applicable to a cloud portal.',
				'selfhosted_license_reset_not_applicable',
			)
		);

		return $response;
	}

	// endregion

	private function decode(string $data)
	{
		try
		{
			return Json::decode($data);
		}
		catch (ArgumentException $e)
		{
			return null;
		}
	}

	private static function normalizeExpirationTimestamp(?Date $date): int
	{
		return $date?->getTimestamp() ?? 0;
	}

	private function isOwnerFilterApplied(IntegratorResponse $response): bool
	{
		$data = $response->getData();

		return is_array($data) && ($data['owner_filter_applied'] ?? null) === true;
	}

	/**
	 * Parses proxy response with dashboard list into DashboardList DTO.
	 *
	 * @return IntegratorResponse<Dto\DashboardList>
	 */
	private function parseDashboardListResponse(IntegratorResponse $response): IntegratorResponse
	{
		if ($response->hasErrors())
		{
			return $response;
		}

		$resultData = $response->getData();

		$innerDashboards = $resultData['dashboards'] ?? [];
		$commonCount = $resultData['common_count'] ?? 0;
		$dashboards = [];

		foreach ($innerDashboards as $dashboardData)
		{
			$jsonMetadata = $this->decode($dashboardData['json_metadata']) ?? [];
			$dateModify = null;
			if (isset($dashboardData['timestamp_modify']))
			{
				$dateModify = DateTime::createFromTimestamp((int)$dashboardData['timestamp_modify']);
			}

			$dashboards[] = new Dto\Dashboard(
				id: $dashboardData['id'],
				title: $dashboardData['title'],
				url: $dashboardData['url'] ?? '',
				editUrl: $dashboardData['edit_url'] ?? '',
				isEditable: $dashboardData['is_editable'] ?? false,
				published: $dashboardData['published'] ?? true,
				nativeFilterConfig: $jsonMetadata['native_filter_configuration'] ?? [],
				dateModify: $dateModify,
				jsonMetadata: $jsonMetadata,
			);
		}

		$dashboardList = new Dto\DashboardList(
			dashboards: $dashboards,
			commonCount: $commonCount,
		);

		return $response->setData($dashboardList);
	}
}
