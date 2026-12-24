<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\External\AiNode\Service;

use Bitrix\AI\Config;
use Bitrix\AI\Facade\Bitrix24;
use Bitrix\AI\Service\BasicAuthToken;
use Bitrix\AI\Service\RequestContext\BizprocContext;
use Bitrix\AI\Service\RequestContext\CallType;
use Bitrix\AI\Service\RequestContext\ContextHeaders;
use Bitrix\AI\Service\RequestContext\ReceiverStatus;
use Bitrix\AiAssistant\Config\Feature\AiNodeFlag;
use Bitrix\AiAssistant\Core\Service\Capability\SkillsResolver;
use Bitrix\AiAssistant\Core\Service\McpServerBuilder;
use Bitrix\AiAssistant\Core\Service\TokenManager;
use Bitrix\AiAssistant\DataProviders\PortalProvider;
use Bitrix\AiAssistant\External\AiNode\Dto\MartaRequestDto;
use Bitrix\AiAssistant\External\AiNode\Dto\MartaSearchRequestDto;
use Bitrix\AiAssistant\External\AiNode\Limiter\RateLimiter;
use Bitrix\AiAssistant\Facade\PortalDetails;
use Bitrix\AiAssistant\Facade\TracedLogger;
use Bitrix\AiAssistant\Facade\User;
use Bitrix\AiAssistant\Logging\TraceIdProvider;
use Bitrix\AiAssistant\Request\Service\Authentication\RequestSignerService;
use Bitrix\Bitrix24\Integration\AI\Enum\Provider;
use Bitrix\Bitrix24\Integration\AI\Enum\RegionCategory;
use Bitrix\Bitrix24\Integration\AI\QueueServerManager;
use Bitrix\Main\Config\Feature;
use Bitrix\Main\Config\Option;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Engine\UrlManager;
use Bitrix\Main\Web\HttpClient;
use Bitrix\Main\Web\Uri;
use RuntimeException;

/**
 * Service client for Marta AI Node
 * Sends requests through queue service to /api/v1/execute endpoint
 */
class MartaAiClient
{
	private const QUEUE_ENDPOINT = '/api/v1/proxy/send';
	private const SUCCESS_CALLBACK_URL = '/bitrix/services/main/ajax.php?action=aiassistant.api.MartaAiNodeWebhook.success';
	private const ERROR_CALLBACK_URL = '/bitrix/services/main/ajax.php?action=aiassistant.api.MartaAiNodeWebhook.error';
	private const DEFAULT_PROVIDER = 'b24ai';
	private const HTTP_CODE_OK = 200;
	private const FEATURE_RUN = 'aiassistant.agent';
	private const FEATURE_SEARCH = 'aiassistant.search';
	private const CATALOG_SOCKET_TIMEOUT = 3;
	private const CATALOG_STREAM_TIMEOUT = 5;
	private const CATALOG_ENDPOINT = '/api/v2/capabilities';

	/**
	 * Execute AI request through queue service
	 *
	 * @param MartaRequestDto $requestDto Request parameters
	 * @return string UUID of the request
	 */
	public function execute(MartaRequestDto $requestDto): string
	{
		if (!$this->isNodeEnabled())
		{
			throw new RuntimeException('Marta node service is not enabled');
		}

		$queueParams = $this->buildQueueParams($requestDto);

		if (!$this->getRateLimiter()->canMakeQuery($requestDto->portalUri))
		{
			$this->getTracedLogger()->error(sprintf(
				'MartaAiClient query limit error. User ID: %s Portal URI: %s',
				$requestDto->userId,
				$requestDto->portalUri,
			));

			throw new RuntimeException('Marta node service query limit error');
		}

		return $this->sendToQueue(
			$queueParams,
			$requestDto->uuid,
			$requestDto->userId,
			$requestDto->portalUri,
			CallType::Agent,
			self::FEATURE_RUN,
			$requestDto->bizprocContext,
		);
	}

	public function search(MartaSearchRequestDto $requestDto): string
	{
		if (!$this->isNodeEnabled())
		{
			throw new RuntimeException('Marta node service is not enabled');
		}

		// Fails before the rate limiter, so a search without an address takes no slot of the shared limit.
		$this->getMartaSearchEndpointUrl();

		if (!$this->getRateLimiter()->canMakeQuery($requestDto->portalUri))
		{
			$this->getTracedLogger()->error(sprintf(
				'MartaAiClient search query limit error. User ID: %s Portal URI: %s',
				$requestDto->userId,
				$requestDto->portalUri,
			));

			throw new RuntimeException('Marta node service query limit error');
		}

		$queueParams = $this->buildSearchQueueParams($requestDto);

		return $this->sendToQueue(
			$queueParams,
			$requestDto->uuid,
			$requestDto->userId,
			$requestDto->portalUri,
			CallType::Interactive,
			self::FEATURE_SEARCH,
			$requestDto->bizprocContext,
		);
	}

	/**
	 * Build parameters for queue service
	 */
	protected function buildQueueParams(MartaRequestDto $requestDto): array
	{
		$endpoint = $this->getMartaEndpointUrl($requestDto->version);
		$signedSubject = $this->getRequestSigner()->signSubject(
			$requestDto->userId,
			$requestDto->subjectPayload,
		);

		$requestParams = $requestDto->toArray();
		$requestParams['uuid'] = $this->getRequestSigner()->signSessionId($requestDto->uuid);
		$languageDirectiveBuilder = $this->getLanguageDirectiveBuilder();
		$languageCode = $languageDirectiveBuilder->resolveLanguageCode($requestDto->userId) ?? 'en';
		$requestParams['context'] = $this->buildContext(
			$requestDto->userId,
			$requestDto->customContext,
			$requestDto->searchMode,
		);
		$requestParams['context']['user']['locale'] = $languageCode;
		$requestParams['mcp'] = ['servers' => $this->buildMcpServerList($requestDto, $signedSubject)];

		$responseType = $requestParams['node']['responseFormat']['type'] ?? 'text';
		$languageDirective = $languageDirectiveBuilder->buildForLanguageCode($languageCode, $responseType);
		if ($languageDirective !== null)
		{
			$requestParams['node']['systemPrompt'] = $languageDirective . "\n\n" . $requestParams['node']['systemPrompt'];
		}

		return [
			'url' => $endpoint,
			'params' => $requestParams,
			'additionalHeaders' => $this->buildAdditionalHeaders($signedSubject),
			'authorization' => $this->getAuthorizationToken(),
			...$this->withErrorCallbackSignature(
				$this->withRequestId($this->getCallbackUrls(), $requestDto->uuid),
				$requestDto->uuid,
			),
		];
	}

	protected function buildSearchQueueParams(MartaSearchRequestDto $requestDto): array
	{
		$signedSubject = $this->getRequestSigner()->signSubject(
			$requestDto->userId,
			$requestDto->subjectPayload,
		);

		$requestParams = $requestDto->toArray();
		$requestParams['uuid'] = $this->getRequestSigner()->signSessionId($requestParams['uuid']);
		$requestParams['context'] = $this->buildContext($requestDto->userId, $requestDto->customContext);
		$requestParams['featureFlags'] = $this->buildSearchFeatureFlags($requestDto);

		return [
			'url' => $this->getMartaSearchEndpointUrl(),
			'params' => $requestParams,
			'additionalHeaders' => $this->buildAdditionalHeaders($signedSubject),
			'authorization' => $this->getAuthorizationToken(),
			...$this->withErrorCallbackSignature(
				$this->withRequestId($this->getCallbackUrls(), $requestDto->uuid),
				$requestDto->uuid,
			),
		];
	}

	/**
	 * Build internal context for the request
	 * This method ensures context is always generated internally and cannot be overridden from outside
	 * Context structure matches Marta API Swagger specification
	 */
	protected function buildContext(int $userId, ?array $customContext = null, ?string $searchMode = null): array
	{
		$context = [
			'user' => User::getUserDataForContextById($userId),
			'custom' => !empty($customContext) ? $customContext : new \stdClass(),
		];

		// Web-search mode travels under context.searchMode (symmetric with chat path).
		if ($searchMode !== null && $searchMode !== '')
		{
			$context['searchMode'] = $searchMode;

			// Движок поиска — по региону/зоне портала (как в chat: SEARCH_PROVIDER).
			// Marta в режиме search-agent выбирает провайдера (tavily/yandex) по нему.
			$searchProvider = $this->resolvePortalSearchProvider($userId);
			if ($searchProvider !== '')
			{
				$context['searchProvider'] = $searchProvider;
			}
		}

		return $context;
	}

	/**
	 * Провайдер веб-поиска, доступный для региона/зоны портала (карта search_provider.zones).
	 * Пусто, если не удалось определить.
	 */
	protected function resolvePortalSearchProvider(int $userId): string
	{
		$data = (new PortalProvider())->getData($userId, '', ['SEARCH_PROVIDER']);

		return (string)($data['SEARCH_PROVIDER'] ?? '');
	}

	/**
	 * Build additional headers for request
	 */
	protected function buildAdditionalHeaders(string $signedSubject): array
	{
		$requestSigner = $this->getRequestSigner();
		$traceIdProvider = $this->getTraceIdProvider();

		return [
			$requestSigner->getHeaderName() => $signedSubject,
			$traceIdProvider->getHeaderName() => $traceIdProvider->getTraceId(),
		];
	}

	/**
	 * Send request to queue service
	 */
	protected function sendToQueue(
		array $params,
		string $uuid,
		int $userId,
		string $portalUri,
		CallType $callType = CallType::Agent,
		string $feature = self::FEATURE_RUN,
		?BizprocContext $bizprocContext = null,
	): string
	{
		$httpClient = $this->buildHttpClient();
		$httpClient->setHeader('x-rate-limit-category', $portalUri);
		$serviceClass = ContextHeaders::applyTo($httpClient, $callType, $feature, $userId, $bizprocContext);
		if ($serviceClass->priority !== null)
		{
			// The class is not recomputed: the signed string and the applied number come from
			// one computation. No number configured — no field, because an empty field reads
			// as zero, and zero is the top class on the receiver.
			$params['priority'] = $serviceClass->priority;
		}
		$queueUrl = $this->getQueueUrl();

		if ($httpClient->post($queueUrl, json_encode($params)) === false)
		{
			$errorMessage = current($httpClient->getError()) ?? 'Unable to send message to queue';
			$this->getTracedLogger()->error(sprintf(
				"MartaAiClient can't send request to queue. User ID: %s, URL: %s. Error: %s",
				$userId,
				$queueUrl,
				$errorMessage,
			));

			throw new RuntimeException("Failed to send request to queue: $errorMessage");
		}

		$statusCode = $httpClient->getStatus();
		if ($statusCode !== self::HTTP_CODE_OK)
		{
			// The reason is told apart for the log only: the exception and its text stay as they
			// were, so nothing outside this method sees a different failure than before.
			$receiverStatus = ReceiverStatus::fromHttpStatus($statusCode);
			$this->getTracedLogger()->error(sprintf(
				"MartaAiClient received non-200 response from queue. User ID: %s, URL: %s. Status: %s. Reason: %s",
				$userId,
				$queueUrl,
				$statusCode,
				$receiverStatus->getReason(),
			));
			ContextHeaders::log(
				$receiverStatus->getLogLevel(),
				'agent node request not accepted: ' . $receiverStatus->getReason(),
				['status' => (int)$statusCode, 'feature' => $feature],
			);

			throw new RuntimeException("Queue service returned status code: $statusCode");
		}

		return $uuid;
	}

	/**
	 * Build HTTP client with default headers
	 */
	protected function buildHttpClient(): HttpClient
	{
		$httpClient = new HttpClient();
		$httpClient->setHeader('Content-Type', 'application/json');
		BasicAuthToken::addHeaderIfAvailable($httpClient);

		return $httpClient;
	}

	/**
	 * Get Marta endpoint URL
	 */
	protected function getMartaEndpointUrl(string $version = '1'): string
	{
		// Route to the codex execute-agent endpoint (separate service URL option).
		if ($version === '2')
		{
			if (PortalDetails::isBox())
			{
				throw new RuntimeException('Marta node v2 is unavailable on Box');
			}

			$v2Url = (string)Option::get('aiassistant', 'node_service_url_v2', '');
			if ($v2Url !== '')
			{
				return $v2Url;
			}

			throw new RuntimeException('Marta node v2 endpoint is not configured');
		}

		//TODO: return to service_url after marta is updated
		if (Option::get('aiassistant', 'use_option_service_url', 'N') === 'Y')
		{
			$url = (string)Option::get('aiassistant', 'node_service_url', '');
			if ($url !== '')
			{
				return $url;
			}
		}

		throw new RuntimeException('Marta node endpoint is not configured');
	}

	protected function getMartaSearchEndpointUrl(): string
	{
		$url = (string)Option::get('aiassistant', 'node_search_service_url', '');
		if ($url !== '')
		{
			return $url;
		}

		throw new RuntimeException('Marta search endpoint is not configured');
	}

	/**
	 * Fetch the skill-domain catalog directly from Marta (CONTRACT-02).
	 * Used by the v2 node form to populate the domain multiselect. Fail-soft:
	 * returns [] on any error so the form degrades gracefully.
	 *
	 * @return array<int, array{id:string,label:string,description:string,requires:string,default_on:bool}>
	 */
	public function getCapabilities(): array
	{
		$v2Url = (string)Option::get('aiassistant', 'node_service_url_v2', '');
		if ($v2Url === '')
		{
			return [];
		}
		try
		{
			// Каталог доменов — на том же хосте, что и v2-эндпоинт, но по пути CATALOG_ENDPOINT.
			$uri = new Uri($v2Url);
			$port = $uri->getPort();
			$catalogUrl = $uri->getScheme() . '://' . $uri->getHost() . ($port ? ':' . $port : '') . self::CATALOG_ENDPOINT;

			$httpClient = $this->buildHttpClient();
			$httpClient->setTimeout(self::CATALOG_SOCKET_TIMEOUT);
			$httpClient->setStreamTimeout(self::CATALOG_STREAM_TIMEOUT);
			$response = $httpClient->get($catalogUrl);
			if ($response === false || $httpClient->getStatus() !== self::HTTP_CODE_OK)
			{
				$this->getTracedLogger()->error(sprintf(
					"MartaAiClient getCapabilities failed. URL: %s, Status: %s",
					$catalogUrl,
					$httpClient->getStatus(),
				));

				return [];
			}

			$data = json_decode($response, true);

			return is_array($data['domains'] ?? null) ? $data['domains'] : [];
		}
		catch (\Throwable)
		{
			return [];
		}
	}

	/**
	 * Get queue service URL
	 */
	protected function getQueueUrl(): string
	{
		if (PortalDetails::isBox())
		{
			return Config::getValue('queue_servers')['default'][0] . self::QUEUE_ENDPOINT;
		}

		$clientRegion = PortalDetails::getPortalZone();
		$shardZone = Bitrix24::getShardZone();

		$provider = Provider::tryFrom(self::DEFAULT_PROVIDER);
		if ($provider === null)
		{
			throw new RuntimeException('Unknown provider ' . self::DEFAULT_PROVIDER);
		}

		$queueServer = (new QueueServerManager(
			RegionCategory::tryFromRegion($clientRegion, $shardZone),
			Config::getValue('queue_servers') ?? [],
		))->getQueueServer($provider);

		if ($queueServer === null)
		{
			throw new RuntimeException('Queue server is not configured');
		}

		return $queueServer . self::QUEUE_ENDPOINT;
	}

	/**
	 * Get default callback URLs
	 */
	protected function getCallbackUrls(): array
	{
		$baseUrl = UrlManager::getInstance()->getHostUrl();

		return [
			'callbackUrl' => $baseUrl . self::SUCCESS_CALLBACK_URL,
			'errorCallbackUrl' => $baseUrl . self::ERROR_CALLBACK_URL,
		];
	}

	/**
	 * Adds the request id to every callback address.
	 *
	 * The receiver reads `rid` only from the callback URL and only as a query parameter, so
	 * a retry of the same request is recognised as a retry rather than as a second request.
	 * Every template already carries a query string, hence `&`.
	 *
	 * @param array $callbackUrls Addresses as built by getCallbackUrls().
	 * @param string $requestId Identity of the request; empty value is accepted by the receiver.
	 * @return array
	 */
	protected function withRequestId(array $callbackUrls, string $requestId): array
	{
		$suffix = '&rid=' . urlencode($requestId);

		return array_map(static fn(string $url): string => $url . $suffix, $callbackUrls);
	}

	/**
	 * Adds the signed request id to the error address only: a queue rejection may carry no signed
	 * body uuid, and the webhook then binds it to the request by `rid` and this signature.
	 */
	protected function withErrorCallbackSignature(array $callbackUrls, string $requestId): array
	{
		if (isset($callbackUrls['errorCallbackUrl']))
		{
			$signature = $this->getCallbackSignatureService()->issue($requestId);
			$callbackUrls['errorCallbackUrl'] .= '&' . AiNodeCallbackSignatureService::QUERY_PARAM . '=' . urlencode($signature);
		}

		return $callbackUrls;
	}

	/**
	 * Get authorization token for Marta service
	 */
	protected function getAuthorizationToken(): string
	{
		return $this->getTokenManager()->getAuthorizationToken();
	}

	protected function buildMcpServerList(MartaRequestDto $requestDto, string $signedSubject): array
	{
		$servers = [];
		$builder = $this->getMcpServerBuilder();

		$internalServer = $builder->buildInternalToolsetServer($requestDto->userId, $requestDto->tools, $signedSubject);
		if ($internalServer !== null)
		{
			$servers[] = $internalServer;
		}

		$externalServers = $builder->buildExternalServerList($requestDto->userId, $requestDto->mcpExternalAuthIds);
		$ragnarokServers = $builder->buildRagnarokServers($requestDto->knowledgeBaseIds);
		$servers = array_merge($servers, $externalServers, $ragnarokServers);

		return array_map(
			fn($server) => $server->toArray(),
			$servers,
		);
	}

	protected function buildSearchFeatureFlags(MartaSearchRequestDto $requestDto): array
	{
		return [
			'webSearch' => SkillsResolver::hasSkill($requestDto->skills, 'web-search'),
			'skills' => SkillsResolver::toWireFormat($requestDto->skills),
		];
	}

	/**
	 * @return bool
	 */
	protected function isNodeEnabled(): bool
	{
		return Feature::isEnabled(AiNodeFlag::class);
	}

	protected function getRequestSigner(): RequestSignerService
	{
		return ServiceLocator::getInstance()->get(RequestSignerService::class);
	}

	protected function getCallbackSignatureService(): AiNodeCallbackSignatureService
	{
		return ServiceLocator::getInstance()->get(AiNodeCallbackSignatureService::class);
	}

	protected function getTraceIdProvider(): TraceIdProvider
	{
		return ServiceLocator::getInstance()->get(TraceIdProvider::class);
	}

	protected function getTracedLogger(): TracedLogger
	{
		return ServiceLocator::getInstance()->get(TracedLogger::class);
	}

	protected function getTokenManager(): TokenManager
	{
		return ServiceLocator::getInstance()->get(TokenManager::class);
	}

	protected function getMcpServerBuilder(): McpServerBuilder
	{
		return ServiceLocator::getInstance()->get(McpServerBuilder::class);
	}

	protected function getRateLimiter(): RateLimiter
	{
		return ServiceLocator::getInstance()->get(RateLimiter::class);
	}

	protected function getLanguageDirectiveBuilder(): LanguageDirectiveBuilder
	{
		return ServiceLocator::getInstance()->get(LanguageDirectiveBuilder::class);
	}
}
