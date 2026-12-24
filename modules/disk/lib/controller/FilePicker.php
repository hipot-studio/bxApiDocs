<?php

declare(strict_types=1);

namespace Bitrix\Disk\Controller;

use Bitrix\Disk\FilePicker\CloudSources;
use Bitrix\Disk\FilePicker\Context;
use Bitrix\Disk\FilePicker\External\ExternalBrowser;
use Bitrix\Disk\FilePicker\External\ExternalImportService;
use Bitrix\Disk\FilePicker\External\ExternalSourceProvider;
use Bitrix\Disk\FilePicker\Filter;
use Bitrix\Disk\FilePicker\Provider;
use Bitrix\Disk\FilePicker\SignedConfig;
use Bitrix\Disk\FilePicker\SourceCatalogueQuery;
use Bitrix\Disk\FilePicker\Validation\StrictInteger;
use Bitrix\Disk\Internals\Engine\Controller;
use Bitrix\Main\Application;
use Bitrix\Main\Engine\ActionFilter;
use Bitrix\Main\Engine\ActionFilter\Attribute\Rule;
use Bitrix\Main\Engine\ActionFilter\HttpMethod;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Diag\LoggerFactory;
use Bitrix\Main\HttpResponse;
use Bitrix\Main\Result;

class FilePicker extends Controller
{
	public function configureActions(): array
	{
		return [
			'getInitialStage' => [
				'+prefilters' => [
					new ActionFilter\HttpMethod([ActionFilter\HttpMethod::METHOD_POST]),
					new ActionFilter\CloseSession(),
				],
			],
			'listChildren' => [
				'+prefilters' => [
					new ActionFilter\HttpMethod([ActionFilter\HttpMethod::METHOD_POST]),
					new ActionFilter\CloseSession(),
				],
			],
			'search' => [
				'+prefilters' => [
					new ActionFilter\HttpMethod([ActionFilter\HttpMethod::METHOD_POST]),
					new ActionFilter\CloseSession(),
				],
			],
			'resolveSelection' => [
				'+prefilters' => [
					new ActionFilter\HttpMethod([ActionFilter\HttpMethod::METHOD_POST]),
					new ActionFilter\CloseSession(),
				],
			],
			'getViewerAttributes' => [
				'+prefilters' => [
					new ActionFilter\HttpMethod([ActionFilter\HttpMethod::METHOD_POST]),
					new ActionFilter\CloseSession(),
				],
			],
		];
	}

	public function getInitialStageAction(
		CurrentUser $currentUser,
		?array $initialStage = null,
		string $objectTypeFilter = Filter::OBJECT_TYPE_ALL,
		array $fileTypeFilters = [],
		array $allowedFileTypes = [],
		int $pageSize = Provider::DEFAULT_PAGE_SIZE,
		bool $includeTotal = false,
		?array $signedConfig = null,
		int $page = Provider::DEFAULT_PAGE,
	): ?array
	{
		$startedAt = microtime(true);
		$isSigned = $signedConfig !== null;
		$signedConfigResult = $this->createSignedConfig($signedConfig, $currentUser);
		if (!$signedConfigResult->isSuccess())
		{
			return $this->processResult(
				$signedConfigResult,
				'getInitialStage',
				$pageSize,
				$includeTotal,
				$isSigned,
				$startedAt,
			);
		}

		$signedConfig = $signedConfigResult->getData()['signedConfig'];
		$initialStage = $this->resolveInitialStage($initialStage, $signedConfig);
		$allowedFileTypes = $this->getAllowedFileTypes($allowedFileTypes, $signedConfig);

		$filterResult = Filter::create($objectTypeFilter, $allowedFileTypes, $fileTypeFilters);
		if (!$filterResult->isSuccess())
		{
			return $this->processResult(
				$filterResult,
				'getInitialStage',
				$pageSize,
				$includeTotal,
				$isSigned,
				$startedAt,
			);
		}

		return $this->processResult(
			$this->createProvider($currentUser, $signedConfig)->getInitialStage(
				$initialStage,
				$filterResult->getData()['filter'],
				$pageSize,
				$includeTotal,
				$page,
			),
			'getInitialStage',
			$pageSize,
			$includeTotal,
			$isSigned,
			$startedAt,
		);
	}

	public function listChildrenAction(
		CurrentUser $currentUser,
		int $storageId,
		int $folderId,
		string $objectTypeFilter = Filter::OBJECT_TYPE_ALL,
		array $fileTypeFilters = [],
		array $allowedFileTypes = [],
		array $order = Provider::DEFAULT_ORDER,
		int $page = Provider::DEFAULT_PAGE,
		int $pageSize = Provider::DEFAULT_PAGE_SIZE,
		bool $includeTotal = false,
		?array $signedConfig = null,
	): ?array
	{
		$startedAt = microtime(true);
		$isSigned = $signedConfig !== null;
		$signedConfigResult = $this->createSignedConfig($signedConfig, $currentUser);
		if (!$signedConfigResult->isSuccess())
		{
			return $this->processResult(
				$signedConfigResult,
				'listChildren',
				$pageSize,
				$includeTotal,
				$isSigned,
				$startedAt,
			);
		}

		$signedConfig = $signedConfigResult->getData()['signedConfig'];
		$allowedFileTypes = $this->getAllowedFileTypes($allowedFileTypes, $signedConfig);

		$filterResult = Filter::create($objectTypeFilter, $allowedFileTypes, $fileTypeFilters);
		if (!$filterResult->isSuccess())
		{
			return $this->processResult(
				$filterResult,
				'listChildren',
				$pageSize,
				$includeTotal,
				$isSigned,
				$startedAt,
			);
		}

		return $this->processResult(
			$this->createProvider($currentUser, $signedConfig)->listChildren(
				$storageId,
				$folderId,
				$filterResult->getData()['filter'],
				$order,
				$page,
				$pageSize,
				$includeTotal,
			),
			'listChildren',
			$pageSize,
			$includeTotal,
			$isSigned,
			$startedAt,
		);
	}

	public function searchAction(
		CurrentUser $currentUser,
		string $query,
		?int $storageId = null,
		string $objectTypeFilter = Filter::OBJECT_TYPE_FILES,
		array $fileTypeFilters = [],
		array $allowedFileTypes = [],
		int $page = Provider::DEFAULT_PAGE,
		int $pageSize = Provider::DEFAULT_PAGE_SIZE,
		bool $includeTotal = false,
		?array $signedConfig = null,
	): ?array
	{
		$startedAt = microtime(true);
		$isSigned = $signedConfig !== null;
		$signedConfigResult = $this->createSignedConfig($signedConfig, $currentUser);
		if (!$signedConfigResult->isSuccess())
		{
			return $this->processResult(
				$signedConfigResult,
				'search',
				$pageSize,
				$includeTotal,
				$isSigned,
				$startedAt,
			);
		}

		$signedConfig = $signedConfigResult->getData()['signedConfig'];
		$allowedFileTypes = $this->getAllowedFileTypes($allowedFileTypes, $signedConfig);

		$filterResult = Filter::create($objectTypeFilter, $allowedFileTypes, $fileTypeFilters);
		if (!$filterResult->isSuccess())
		{
			return $this->processResult(
				$filterResult,
				'search',
				$pageSize,
				$includeTotal,
				$isSigned,
				$startedAt,
			);
		}

		return $this->processResult(
			$this->createProvider($currentUser, $signedConfig)->search(
				$query,
				$filterResult->getData()['filter'],
				$page,
				$pageSize,
				$storageId,
				$includeTotal,
			),
			'search',
			$pageSize,
			$includeTotal,
			$isSigned,
			$startedAt,
		);
	}

	public function resolveSelectionAction(
		CurrentUser $currentUser,
		array $objectIds,
		string $selectionMode = SignedConfig::SELECTION_MODE_SINGLE,
		#[StrictInteger]
		?int $maxItems = null,
		array $allowedFileTypes = [],
		?array $signedConfig = null,
	): ?array
	{
		$startedAt = microtime(true);
		$isSigned = $signedConfig !== null;
		$signedConfigResult = $this->createSignedConfig($signedConfig, $currentUser);
		if (!$signedConfigResult->isSuccess())
		{
			return $this->processResult(
				$signedConfigResult,
				'resolveSelection',
				null,
				false,
				$isSigned,
				$startedAt,
			);
		}

		$signedConfig = $signedConfigResult->getData()['signedConfig'];

		return $this->processResult(
			$this->createProvider($currentUser, $signedConfig)->resolveSelection(
				$objectIds,
				$selectionMode,
				$maxItems,
				$allowedFileTypes,
			),
			'resolveSelection',
			null,
			false,
			$isSigned,
			$startedAt,
		);
	}

	/**
	 * The signed config is validated and bound to the user and the site as everywhere else, but it does not
	 * narrow the answer: the right to preview a file is the right to read it, not a match with the types the
	 * host allows to select.
	 */
	public function getViewerAttributesAction(
		CurrentUser $currentUser,
		array $objectIds,
		?array $signedConfig = null,
	): ?array
	{
		$startedAt = microtime(true);
		$isSigned = $signedConfig !== null;
		$signedConfigResult = $this->createSignedConfig($signedConfig, $currentUser);
		if (!$signedConfigResult->isSuccess())
		{
			return $this->processResult(
				$signedConfigResult,
				'getViewerAttributes',
				null,
				false,
				$isSigned,
				$startedAt,
			);
		}

		$signedConfig = $signedConfigResult->getData()['signedConfig'];

		return $this->processResult(
			$this->createProvider($currentUser, $signedConfig)->getViewerAttributes($objectIds),
			'getViewerAttributes',
			null,
			false,
			$isSigned,
			$startedAt,
		);
	}

	#[Rule\HttpMethod([HttpMethod::METHOD_POST])]
	#[Rule\CloseSession]
	public function listSourcesAction(
		CurrentUser $currentUser,
		string $query = '',
		?string $group = null,
		int $offset = 0,
		int $limit = SourceCatalogueQuery::DEFAULT_LIMIT,
		?array $signedConfig = null,
	): ?array
	{
		$startedAt = microtime(true);
		$isSigned = $signedConfig !== null;
		$signedConfigResult = $this->createSignedConfig($signedConfig, $currentUser);
		if (!$signedConfigResult->isSuccess())
		{
			return $this->processResult(
				$signedConfigResult,
				'listSources',
				$limit,
				false,
				$isSigned,
				$startedAt,
			);
		}

		return $this->processResult(
			$this->createProvider($currentUser, $signedConfigResult->getData()['signedConfig'])->listSources(
				$query,
				$group,
				$offset,
				$limit,
			),
			'listSources',
			$limit,
			false,
			$isSigned,
			$startedAt,
		);
	}

	#[Rule\HttpMethod([HttpMethod::METHOD_POST])]
	#[Rule\CloseSession]
	public function getCloudSourcesAction(CurrentUser $currentUser, string $query = ''): ?array
	{
		$startedAt = microtime(true);

		return $this->processResult(
			$this->createCloudSources($currentUser)->getSources($query),
			'getCloudSources',
			null,
			false,
			false,
			$startedAt,
		);
	}

	/**
	 * The session is freed inside, before the requests to the cloud service: see {@see releaseSession()}.
	 */
	#[Rule\HttpMethod([HttpMethod::METHOD_POST])]
	public function listCloudFolderAction(
		CurrentUser $currentUser,
		string $serviceId,
		string $path,
		string $folderId = '',
		array $allowedFileTypes = [],
	): ?array
	{
		$startedAt = microtime(true);

		return $this->processResult(
			$this->createCloudSources($currentUser)->listFolder($serviceId, $path, $folderId, $allowedFileTypes),
			'listCloudFolder',
			null,
			false,
			false,
			$startedAt,
		);
	}

	/**
	 * @param array|null $signedConfig
	 */
	#[Rule\HttpMethod([HttpMethod::METHOD_POST])]
	#[Rule\CloseSession]
	public function listExternalSourcesAction(CurrentUser $currentUser, $signedConfig = null): ?array
	{
		return $this->runExternalAction(
			$currentUser,
			$signedConfig,
			static fn (int $userId): Result => (new ExternalSourceProvider($userId))->listSources(),
		);
	}

	#[Rule\HttpMethod([HttpMethod::METHOD_POST])]
	public function getExternalAuthorizationUrlAction(CurrentUser $currentUser, string $provider): ?array
	{
		return $this->runExternalAction($currentUser, null, function (int $userId) use ($provider): Result {
			$session = Application::getInstance()->getSession();
			if (!$session->isStarted() && !$session->start())
			{
				return ExternalSourceProvider::error('oauth_initialization_failed');
			}

			try
			{
				return (new ExternalSourceProvider($userId))->getAuthorizationUrl($provider);
			}
			finally
			{
				$this->releaseSession();
			}
		});
	}

	#[Rule\DisablePrefilters([ActionFilter\Csrf::class, HttpMethod::class])]
	#[Rule\HttpMethod([HttpMethod::METHOD_GET])]
	public function externalOAuthReturnAction(): HttpResponse
	{
		$failed = $this->getRequest()->getQuery('auth_service_error') !== null;
		$signal = $failed ? '#external-auth-error' : '#external-auth-ok';
		$script = $this->getRequest()->getQuery('nativeGoogle') === 'Y'
			? "if(window.opener){window.opener.location.hash='$signal';}window.close();"
			: "window.opener?.postMessage('$signal', window.location.origin);window.close();"
		;
		$nonce = base64_encode(random_bytes(16));

		return (new HttpResponse())
			->addHeader('Content-Type', 'text/html; charset=UTF-8')
			->addHeader('Cache-Control', 'no-store')
			->addHeader('Content-Security-Policy', "default-src 'none'; script-src 'nonce-$nonce'; frame-ancestors 'none'")
			->setContent("<!doctype html><script nonce=\"$nonce\">$script</script>")
		;
	}

	#[Rule\HttpMethod([HttpMethod::METHOD_POST])]
	public function disconnectExternalSourceAction(
		CurrentUser $currentUser,
		string $provider,
		string $connectionId,
	): ?array
	{
		return $this->runExternalAction(
			$currentUser,
			null,
			static fn (int $userId): Result => (new ExternalImportService($userId))->disconnect($provider, $connectionId),
		);
	}

	/**
	 * @param array|null $signedConfig
	 */
	#[Rule\HttpMethod([HttpMethod::METHOD_POST])]
	#[Rule\CloseSession]
	public function listExternalChildrenAction(
		CurrentUser $currentUser,
		string $provider,
		string $connectionId,
		?string $folderId = null,
		?string $path = null,
		$signedConfig = null,
		array $allowedFileTypes = [],
		?string $cursor = null,
	): ?array
	{
		return $this->runExternalAction($currentUser, $signedConfig, function (int $userId, ?SignedConfig $config) use (
			$provider,
			$connectionId,
			$folderId,
			$path,
			$allowedFileTypes,
			$cursor,
		): Result {
			$result = Filter::create(Filter::OBJECT_TYPE_ALL, $this->getAllowedFileTypes($allowedFileTypes, $config));
			if (!$result->isSuccess())
			{
				return ExternalSourceProvider::error('invalid_context');
			}

			return (new ExternalBrowser(new ExternalSourceProvider($userId)))->listChildren(
				$provider,
				$connectionId,
				$folderId,
				$path,
				$result->getData()['filter'],
				$cursor,
			);
		});
	}

	/**
	 * @param array|null $signedConfig
	 * @param bool|int|string $downloadFirstChunk
	 */
	#[Rule\HttpMethod([HttpMethod::METHOD_POST])]
	public function startExternalImportAction(
		CurrentUser $currentUser,
		string $provider,
		string $connectionId,
		string $externalId,
		$signedConfig = null,
		$downloadFirstChunk = false,
		?string $retryToken = null,
	): ?array
	{
		$downloadFirstChunk = in_array($downloadFirstChunk, [true, 1, 'true', '1'], true);

		return $this->runExternalAction(
			$currentUser,
			$signedConfig,
			static fn (int $userId): Result => (new ExternalImportService($userId))->start(
				$provider,
				$connectionId,
				$externalId,
				$downloadFirstChunk,
				$retryToken,
			),
		);
	}

	/**
	 * @param int|string $importId
	 */
	#[Rule\HttpMethod([HttpMethod::METHOD_POST])]
	public function uploadExternalImportChunkAction(
		CurrentUser $currentUser,
		string $provider,
		string $connectionId,
		$importId,
	): ?array
	{
		return $this->runExternalAction(
			$currentUser,
			null,
			fn (int $userId): Result => $this->continueExternalImport(
				$importId,
				static fn (int $id): Result =>
					(new ExternalImportService($userId))->uploadChunk($provider, $connectionId, $id),
			),
		);
	}

	/**
	 * @param array|null $signedConfig
	 * @param int|string $importId
	 */
	#[Rule\HttpMethod([HttpMethod::METHOD_POST])]
	public function finishExternalImportAction(
		CurrentUser $currentUser,
		string $provider,
		string $connectionId,
		$importId,
		$signedConfig = null,
		?string $retryToken = null,
	): ?array
	{
		return $this->runExternalAction(
			$currentUser,
			$signedConfig,
			fn (int $userId, ?SignedConfig $config): Result => $this->continueExternalImport(
				$importId,
				static fn (int $id): Result =>
					(new ExternalImportService($userId))->finish($provider, $connectionId, $id, $config, $retryToken),
			),
		);
	}

	private function continueExternalImport(mixed $importId, \Closure $operation): Result
	{
		$fromForm = is_string($importId) && preg_match('/\A[1-9][0-9]*\z/', $importId) === 1;
		$id = is_int($importId) || $fromForm ? filter_var($importId, FILTER_VALIDATE_INT) : false;

		return $id !== false && $id > 0
			? $operation($id)
			: ExternalSourceProvider::error('import_not_found')
		;
	}

	// The engine casts an explicit null to [] for array-typed action parameters.
	private function runExternalAction(CurrentUser $currentUser, mixed $signedConfig, \Closure $action): ?array
	{
		$userId = (int)$currentUser->getId();
		if (!ExternalSourceProvider::isEnabled($userId))
		{
			$result = ExternalSourceProvider::error('feature_disabled');
		}
		elseif ($signedConfig !== null && !is_array($signedConfig))
		{
			$result = ExternalSourceProvider::error('invalid_context');
		}
		else
		{
			$config = $this->createSignedConfig($signedConfig, $currentUser);
			$result = $config->isSuccess()
				? $action($userId, $config->getData()['signedConfig'])
				: ExternalSourceProvider::error('invalid_context')
			;
		}

		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		return $result->getData();
	}

	protected function createProvider(CurrentUser $currentUser, ?SignedConfig $signedConfig): Provider
	{
		return new Provider(new Context((int)$currentUser->getId(), $signedConfig));
	}

	protected function createCloudSources(CurrentUser $currentUser): CloudSources
	{
		return new CloudSources((int)$currentUser->getId(), releaseSession: $this->releaseSession(...));
	}

	/**
	 * Writes the session down and releases its lock, so the other requests of the user do not wait for a cloud
	 * service. The session-local storage (OAuth state of a sign-in link) is written at the epilog otherwise,
	 * when the session is already closed, so it goes first.
	 */
	protected function releaseSession(): void
	{
		$application = Application::getInstance();
		$application->getSessionLocalStorageManager()->save();
		$application->getSession()->save();
	}

	private function resolveInitialStage(?array $requestStage, ?SignedConfig $signedConfig): array
	{
		$signedStage = $signedConfig?->getInitialStage();
		if ($signedStage === null)
		{
			return $this->normalizeUnsignedInitialStage($requestStage ?? Provider::DEFAULT_INITIAL_STAGE);
		}

		$requestStageType = $requestStage['type'] ?? null;
		if (in_array($requestStageType, [
			Provider::INITIAL_STAGE_SOURCES,
			Provider::INITIAL_STAGE_RECENT,
		], true))
		{
			return $requestStage;
		}

		return $signedStage;
	}

	private function normalizeUnsignedInitialStage(array $initialStage): array
	{
		if (($initialStage['type'] ?? null) !== Provider::INITIAL_STAGE_FOLDER)
		{
			return $initialStage;
		}

		foreach (['storageId', 'folderId'] as $field)
		{
			$value = $initialStage[$field] ?? null;
			if (!is_string($value) || preg_match('/^[1-9][0-9]*$/D', $value) !== 1)
			{
				continue;
			}

			$normalized = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
			if ($normalized !== false)
			{
				$initialStage[$field] = $normalized;
			}
		}

		return $initialStage;
	}

	private function createSignedConfig(?array $signedConfig, CurrentUser $currentUser): Result
	{
		$result = new Result();
		if ($signedConfig === null)
		{
			return $result->setData(['signedConfig' => null]);
		}

		$currentSiteId = defined('SITE_ID') && SITE_ID !== '' ? (string)SITE_ID : null;

		return SignedConfig::createFromSignedArray(
			$signedConfig,
			(int)$currentUser->getId(),
			$currentSiteId,
		);
	}

	private function getAllowedFileTypes(array $requestFileTypes, ?SignedConfig $signedConfig): array
	{
		return $signedConfig?->getAllowedFileTypes() ?? $requestFileTypes;
	}

	private function processResult(
		Result $result,
		string $action,
		?int $pageSize,
		bool $includeTotal,
		bool $isSigned,
		float $startedAt,
	): ?array
	{
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());
			foreach ($result->getErrors() as $error)
			{
				$this->writeFailureDiagnostic([
					'action' => $action,
					'errorCode' => (string)$error->getCode(),
					'pageSize' => $pageSize,
					'includeTotal' => $includeTotal,
					'mode' => $isSigned ? 'signed' : 'simple',
					'elapsedBucket' => $this->getElapsedBucket($startedAt),
				]);
			}

			return null;
		}

		return $result->getData();
	}

	protected function writeFailureDiagnostic(array $context): void
	{
		(new LoggerFactory())
			->createById('disk.filePicker')
			?->warning('File picker request failed.', $context)
		;
	}

	private function getElapsedBucket(float $startedAt): string
	{
		$elapsedMilliseconds = (microtime(true) - $startedAt) * 1000;

		return match (true)
		{
			$elapsedMilliseconds < 10 => 'under_10ms',
			$elapsedMilliseconds < 50 => 'under_50ms',
			$elapsedMilliseconds < 200 => 'under_200ms',
			$elapsedMilliseconds < 1000 => 'under_1000ms',
			default => 'at_least_1000ms',
		};
	}
}
