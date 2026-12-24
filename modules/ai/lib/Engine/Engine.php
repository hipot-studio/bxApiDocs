<?php

namespace Bitrix\AI\Engine;

use Bitrix\AI\Agreement;
use Bitrix\AI\Cache\EngineResultCache;
use Bitrix\AI\Context;
use Bitrix\AI\Config;
use Bitrix\AI\Facade\Analytics;
use Bitrix\AI\Facade\Bitrix24;
use Bitrix\AI\Facade\User;
use Bitrix\AI\History;
use Bitrix\AI\Image\ImageReference;
use Bitrix\AI\Payload\IPayload;
use Bitrix\AI\Payload\Prompt;
use Bitrix\AI\Quality;
use Bitrix\AI\Public\Dto\CompanyQuotaError;
use Bitrix\AI\Public\Dto\ModeSnapshot;
use Bitrix\AI\Public\Service\CompanyQuotaModeService;
use Bitrix\AI\QueueJob;
use Bitrix\AI\Result;
use Bitrix\AI\Role\RoleManager;
use Bitrix\AI\Service\BasicAuthToken;
use Bitrix\AI\Service\RequestContext;
use Bitrix\AI\Services\ImageService;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Error;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\SystemException;
use Bitrix\Main\Text\Encoding;
use Bitrix\Main\Web\HttpClient;
use Bitrix\Main\Web\Json;
use Bitrix\Vibecodeconnector\Public\Provider\AiLimits\AiLimitsDetailsProvider;
use Bitrix\Vibecodeconnector\Public\Provider\AiLimits\AiLimitsUrlProvider;

abstract class Engine
{
	protected const CATEGORY_CODE = '';
	protected const ENGINE_NAME = '';
	protected const ENGINE_CODE = '';
	protected const AGREEMENT_CODE = '';
	protected const FEATURE_CODE = '';
	protected const SHARD_PREFIX = '';
	protected const REQUIRES_PERSONAL_DATA_OBFUSCATION = true;

	private const MAX_IMAGES_PER_REQUEST = 8;
	/** Public because the queue has to know which parameter is per-charge and not per-request. */
	public const PARAM_CONSUMPTION_ID = 'consumptionId';
	protected const PARAM_QUALITY = 'qualityParam';

	protected const URL_COMPLETIONS_QUEUE_DEFAULT = '';
	protected const URL_COMPLETIONS_QUEUE_PATH = '/api/v1/proxy/send';
	protected const HTTP_STATUS_OK = 200;

	// Wire contract with aiproxy: must match Bitrix\AiProxy\Controller\Query::ERROR_CODE_COULD_NOT_LOCK.
	public const ERROR_CODE_COULD_NOT_LOCK = 'could_not_lock';

	protected ImageService $imageService;
	protected int $modelContextLimit = 0;
	protected array $params = [];
	/** @var ImageReference[] */
	protected array $images = [];
	protected bool $historyState = false;
	protected bool $cache = false;
	protected bool $isModeResponseJson = false;
	protected ?ResponseFormat $responseFormat = null;
	protected bool $reasoningMode = false;
	protected int $historyGroupId = -1;//Group ID for save history. -1 - no grouped, 0 - first item of group
	protected ?IPayload $payload = null;
	protected $onSuccessCallback;
	protected $onErrorCallback;
	protected QueueJob|null $queueJob = null;
	protected int $queueJobTtl = QueueJob::DEFAULT_TTL;
	private ?array $contextMessages = null;
	private array $analyticData = [
		'category' => '',
		'type' => '',
		'c_section' => '',
		'c_element' => '',
		'c_sub_section' => '',
	];

	private bool $shouldSkipAgreement = false;
	private ?ModeSnapshot $companyQuotaMode = null;
	private ?RequestContext\AccessRefusal $responseAccessRefusal = null;
	private bool $responseErrorHistoryWritten = false;
	private ?Error $responseMappedError = null;

	public function getCompanyQuotaMode(): ModeSnapshot
	{
		return $this->companyQuotaMode ??= $this instanceof ThirdParty
			? new ModeSnapshot(ModeSnapshot::LEGACY, 0, null)
			: CompanyQuotaModeService::getInstance()->resolve($this->context);
	}

	/** @internal Restores trusted queue metadata, never request parameters. */
	public function restoreCompanyQuotaMode(ModeSnapshot $snapshot): void
	{
		$this->companyQuotaMode = $snapshot;
	}

	public function mapCompanyQuotaError(
		Error $error,
		?RequestContext\AccessRefusal $refusal,
		?AiLimitsDetailsProvider $detailsProvider = null,
	): Error
	{
		if ($refusal === null || !$refusal->isQuota() || $refusal->isUserLimit()
			|| !$this->getCompanyQuotaMode()->isCompany())
		{
			return $error;
		}

		$moduleId = $this->context->getModuleId();
		if ($moduleId === 'im' && !CompanyQuotaModeService::canShowImQuotaDetails($this->context->getUserId()))
		{
			return new Error($error->getMessage(), CompanyQuotaError::CODE);
		}

		$details = null;
		if ($detailsProvider !== null)
		{
			$details = $detailsProvider->forCompany();
		}
		elseif (Loader::includeModule('vibecodeconnector')
			&& method_exists(AiLimitsDetailsProvider::class, 'forCompany'))
		{
			$details = ServiceLocator::getInstance()->get(AiLimitsDetailsProvider::class)->forCompany();
		}
		$detailsUrl = Loader::includeModule('vibecodeconnector') ? (new AiLimitsUrlProvider())->getCompanyUrl() : '';

		return CompanyQuotaError::fromConfirmedQuota(
			$error,
			true,
			$detailsUrl,
			$details?->type,
			$details,
			usePaidPromo: in_array($moduleId, ['crm', 'landing', 'call', 'im', 'tasks'], true),
			useHelpdeskPaidPromo: in_array($moduleId, ['crm', 'im', 'tasks'], true),
			linkToHelpdeskPaidPromo: $moduleId === 'tasks',
		);
	}

	public function __construct(
		protected Context $context,
		mixed $data = null
	){
	}

	public function setQueueJobTtl(int $ttl): static
	{
		if ($ttl <= 0 || $ttl > QueueJob::MAX_TTL)
		{
			throw new \InvalidArgumentException(
				sprintf('Queue job TTL must be between 1 and %d seconds', QueueJob::MAX_TTL)
			);
		}

		$this->queueJobTtl = $ttl;

		return $this;
	}

	public function getQueueJobTtl(): int
	{
		return $this->queueJobTtl;
	}

	/**
	 * Sets id of the limit consumption charged for the request.
	 */
	public function setConsumptionId(string $consumptionId): void
	{
		if (!empty($consumptionId))
		{
			$this->setParameters([self::PARAM_CONSUMPTION_ID => $consumptionId]);
		}
	}

	/**
	 * Returns id of the limit consumption charged for the request.
	 */
	public function getConsumptionId(): string
	{
		if (empty($this->params[self::PARAM_CONSUMPTION_ID]))
		{
			return '';
		}

		$consumptionId = $this->params[self::PARAM_CONSUMPTION_ID];
		if (!is_string($consumptionId))
		{
			return '';
		}

		return $consumptionId;
	}

	public function setQuality(string $quality): void
	{
		if (!empty($quality))
		{
			$this->setParameters([self::PARAM_QUALITY => $quality]);
		}
	}

	public function getQuality(): string
	{
		if (empty($this->params[self::PARAM_QUALITY]))
		{
			return '';
		}

		$quality = $this->params[self::PARAM_QUALITY];
		if (!is_string($quality))
		{
			return '';
		}

		return $quality;
	}

	/**
	 * Returns Engine's category.
	 *
	 * @return string
	 */
	public function getCategory(): string
	{
		return static::CATEGORY_CODE;
	}

	/**
	 * Returns Engine's name.
	 *
	 * @return string
	 */
	public function getName(): string
	{
		return static::ENGINE_NAME;
	}

	/**
	 * Returns Engine's code.
	 *
	 * @return string
	 */
	public function getCode(): string
	{
		return static::ENGINE_CODE;
	}

	/**
	 * Returns whether the engine requires personal data obfuscation.
	 *
	 * @return bool
	 */
	public function requiresPersonalDataObfuscation(): bool
	{
		return static::REQUIRES_PERSONAL_DATA_OBFUSCATION;
	}

	/**
	 * Returns context limit in tokens.
	 * @return int
	 */
	public function getContextLimit(): int
	{
		return $this->modelContextLimit;
	}

	/**
	 * Stores payload for future request.
	 *
	 * @param IPayload $payload Payload.
	 * @return void
	 */
	public function setPayload(IPayload $payload): void
	{
		$this->payload = $payload;
	}

	/**
	 * Returns stored payload.
	 *
	 * @return IPayload|null
	 */
	public function getPayload(): ?IPayload
	{
		if (!$this->payload)
		{
			throw new SystemException('Before using Payload you must set it.');
		}

		return $this->payload;
	}

	/**
	 * Returns current context.
	 *
	 * @return Context
	 */
	public function getContext(): Context
	{
		return $this->context;
	}

	/**
	 * Sets additional parameters for future request to Engine.
	 * Method replace old parameters, if they were set.
	 *
	 * @param array $params Array of parameters (linear array key to value).
	 * @return void
	 */
	public function setParameters(array $params): void
	{
		$this->params = array_merge($this->params, $params);
	}

	/**
	 * Extension of setParameters(), forbids setting by user important engine params,
	 * such as allowed query cost (for example).
	 *
	 * @see setParameters()
	 * @param array $params
	 * @return void
	 */
	public function setUserParameters(array $params): void
	{
		$this->setParameters($params);
	}

	/**
	 * In Engine's class must return array of system parameters.
	 *
	 * @return array
	 */
	protected function getSystemParameters(): array
	{
		return [];
	}

	/**
	 * Returns all current default and custom parameters.
	 *
	 * @return array
	 */
	public function getParameters(): array
	{
		return array_merge(
			$this->getSystemParameters(),
			$this->params,
			\Bitrix\AI\Engine::getConfigParameters($this->getCode())
		);
	}

	/**
	 * Sets images for vision engine requests.
	 * Images are stored separately from parameters to avoid queue payload bloat.
	 */
	public function setImages(array $images): static
	{
		if (count($images) > self::MAX_IMAGES_PER_REQUEST)
		{
			throw new ArgumentException(
				sprintf('Too many images: %d provided, max %d allowed', count($images), self::MAX_IMAGES_PER_REQUEST)
			);
		}

		foreach ($images as $image)
		{
			if (!$image instanceof ImageReference)
			{
				throw new ArgumentException('Expected ImageReference instances');
			}
		}
		$this->images = $images;

		return $this;
	}

	public function getImages(): array
	{
		return $this->images;
	}

	/**
	 * Returns compact image metadata for diagnostic storage (b_ai_history).
	 * Does not include image data — only type, URL, or size.
	 */
	public function getImageDiagnostics(): array
	{
		return array_map(
			fn(ImageReference $image) => $image->toDiagnostic(),
			$this->images,
		);
	}

	/**
	 * Prepares images for the request body before any limit is charged.
	 * Returns false when the images of the current message cannot be sent.
	 *
	 * @return bool
	 */
	public function prepareImages(): bool
	{
		return true;
	}

	/**
	 * Write or not history, in depend on $state.
	 *
	 * @param bool $state True to write, false otherwise.
	 * @return void
	 */
	public function setHistoryState(bool $state): void
	{
		$this->historyState = $state;
	}

	/**
	 * Extension of setAnalyticData(), set same data for analytic,
	 *
	 * @see setAnalyticData()
	 * @param string[] $analyticData
	 * @return void
	 */
	public function setAnalyticData(array $analyticData): void
	{
		$this->analyticData = array_merge($this->analyticData, array_intersect_key($analyticData, $this->analyticData));
	}

	/**
	 * Get analytic data
	 *
	 * @return array|string[]
	 */
	public function getAnalyticData(): array
	{
		return $this->analyticData;
	}

	/**
	 * Returns true, if history will be written in current request.
	 *
	 * @return bool
	 */
	final public function shouldWriteHistory(): bool
	{
		$userId = $this->getContext()->getUserId();
		if ($userId && History\Manager::shouldDisableHistoryForUser($userId))
		{
			return false;
		}

		return $this->historyState || History\Manager::shouldAlwaysWrite();
	}

	/**
	 * Set ID of history group
	 * -1 - no grouped, 0 - first item of group
	 * @param int $groupId
	 * @return void
	 */
	public function setHistoryGroupId(int $groupId): void
	{
		$this->historyGroupId = $groupId;
	}

	/**
	 * Get ID of history group
	 * -1 - no grouped, 0 - first item of group
	 * @return int
	 */
	public function getHistoryGroupId(): int
	{
		return $this->historyGroupId;
	}

	/**
	 * Writes history if shouldWriteHistory() allows it.
	 *
	 * @param Result $result Engine's work result.
	 * @return void
	 */
	public function writeHistory(Result $result): void
	{
		if ($this->shouldWriteHistory())
		{
			(new History\Manager($this))->writeHistory($result);
		}
	}

	/**
	 * Writes error response in history if shouldWriteHistory() allows it and the `write_errors` option is on.
	 *
	 * @param Error $error Error instance.
	 * @return void
	 */
	public function writeErrorInHistory(Error $error): void
	{
		if ($this->shouldWriteHistory() && Config::getValue('write_errors') === 'Y')
		{
			$errorMessage = "[ERROR] {$error->getCode()} {$error->getMessage()}";
			$fakeResult = new Result($errorMessage, $errorMessage);

			(new History\Manager($this))->writeHistory($fakeResult);
		}
	}

	/**
	 * Sets callback, that will be called on successful request.
	 * This callback will receive Result object as input parameter.
	 *
	 * @see \Bitrix\AI\Result
	 * @param callable $callback Function will be called.
	 * @return void
	 */
	public function onSuccess(callable $callback): void
	{
		$this->onSuccessCallback = $callback;
	}

	/**
	 * Sets callback, that will be called on any error occurred.
	 * This callback will receive Error object as input parameter.
	 *
	 * @see \Bitrix\Main\Error
	 * @param callable $callback Function will be called.
	 * @return void
	 */
	public function onError(callable $callback): void
	{
		$this->onErrorCallback = $callback;
	}

	/**
	 * Decodes response. If error occurred, returns null and sends Error to onErrorCallback.
	 *
	 * @param string $response String response from Engine.
	 * @return array|null
	 */
	protected function decodeResponse(string $response): ?array
	{
		try
		{
			$decoded = Json::decode($response);
		}
		catch (\Exception $e)
		{
			$this->onResponseError($e->getMessage(), $e->getCode());

			return null;
		}

		if (!is_array($decoded))
		{
			$this->onResponseError('Response is not a JSON object or array', 'unexpected_response');

			return null;
		}

		return $decoded;
	}

	/**
	 * Returns true if current Engine is third party application.
	 *
	 * @return bool
	 */
	public function isThirdParty(): bool
	{
		return false;
	}

	/**
	 * Returns true if Engine is expired (in REST Application case for example).
	 *
	 * @return bool
	 */
	public function isExpired(): bool
	{
		return false;
	}

	/**
	 * Returns message's length in tokens.
	 *
	 * @param Context\Message $message Message item.
	 * @return int
	 */
	protected function getMessageLength(Context\Message $message): int
	{
		return 0;
	}

	/**
	 * Returns array of messages, that represents as Context of current request.
	 * Each item must contain at least one key `content`.
	 *
	 * @return Context\Message[]
	 */
	public function getMessages(): array
	{
		if ($this->contextMessages !== null)
		{
			return $this->contextMessages;
		}

		$this->contextMessages = [];
		$firstMessage = null;

		$length = 0;
		while ($messages = $this->context->getMessages())
		{
			foreach ($messages as $message)
			{
				$length += $this->getMessageLength($message);
				if ($length < $this->getContextLimit())
				{
					if ($message->getMeta('is_original_message'))
					{
						$firstMessage = $message;
					}
					else
					{
						$this->contextMessages[] = $message;
					}
				}
				else
				{
					break 2;
				}
			}
		}

		$this->contextMessages = array_reverse($this->contextMessages);
		if (!empty($firstMessage))
		{
			array_unshift($this->contextMessages, $firstMessage);
		}

		return $this->contextMessages;
	}

	/**
	 * Returns additional query params.
	 *
	 * @return array
	 */
	protected function getPostParams(): array
	{
		return [];
	}

	/**
	 * Return prepared post.
	 *
	 * @param array $additionalParams
	 * @return array
	 */
	protected function preparePostParams(array $additionalParams = []): array
	{
		$postParams = $this->getPostParams();// !important getPostParams() before merge
		$postParams = array_merge($this->getParameters(), $postParams, $additionalParams);

		return $postParams;
	}

	/**
	 * On response success.
	 *
	 * @param mixed $response
	 * @param EngineResultCache $cacheManager
	 * @param bool $cached
	 * @return void
	 */
	function onResponseSuccess(mixed $response, EngineResultCache $cacheManager, bool $cached = false): void
	{
		if (!$cached && $this->isCache())
		{
			$cacheManager->store($response);
		}

		$status = null;
		if (Analytics::isVoiceWidgetAudio($this, $this->analyticData))
		{
			try
			{
				$status = Analytics::getVoiceWidgetResultStatus($this->getResultFromRaw($response, $cached)->getPrettifiedData());
			}
			catch (\Throwable)
			{
				$status = Analytics::VOICE_WIDGET_STATUS_ERROR_B24;
			}
		}

		Analytics::engineGenerateResultEvent(
			($cached) ? 'generate_reusage' : 'generate',
			$this,
			$this->analyticData,
			$status
		);

		$result = $this->getResultFromRaw($response, $cached);
		$this->writeHistory($result);

		if ($this->getPayload()->getRole() !== null)
		{
			$roleManager = new RoleManager(User::getCurrentUserId(), User::getUserLanguage());
			$roleManager->addRecentRole($this->getPayload()->getRole());
		}

		if (is_callable($this->onSuccessCallback))
		{
			call_user_func($this->onSuccessCallback, $result);
		}
	}

	/**
	 * On post response error.
	 *
	 * @param string $message
	 * @param string $status
	 * @return void
	 */
	function onResponseError(string $message, string $status): void
	{
		$error = new Error(
			$message,
			$status
		);
		if (!$this->responseErrorHistoryWritten)
		{
			$this->writeErrorInHistory($error);
		}

		if (is_callable($this->onErrorCallback))
		{
			$rawErrorCode = $error->getCode();
			$errorCode = (int)$rawErrorCode;
			if ($errorCode == 100 || $errorCode >= 500 || $rawErrorCode === self::ERROR_CODE_COULD_NOT_LOCK)
			{
				$errorForUser = new Error(Loc::getMessage('AI_ENGINE_ERROR_PROVIDER'), 'AI_ENGINE_ERROR_PROVIDER');
			}
			else
			{
				$errorForUser = new Error(Loc::getMessage('AI_ENGINE_ERROR_OTHER'), 'AI_ENGINE_ERROR_OTHER');
			}
			$errorForUser = $this->responseMappedError
				?? $this->mapCompanyQuotaError($errorForUser, $this->responseAccessRefusal);
			Analytics::sendVoiceWidgetAudioError(
				$this,
				$this->analyticData,
				$errorForUser->getCode() === 'AI_ENGINE_ERROR_PROVIDER'
					? Analytics::VOICE_WIDGET_STATUS_ERROR_PROVIDER
					: Analytics::VOICE_WIDGET_STATUS_ERROR_B24,
			);
			call_user_func($this->onErrorCallback, $errorForUser);
		}
	}

	protected function createHttpClient(): HttpClient
	{
		return new HttpClient();
	}

	protected function onResponseAccessRefusal(
		string $message,
		string $status,
		?RequestContext\AccessRefusal $refusal,
		bool $historyWritten = false,
		?Error $mappedError = null,
	): void
	{
		$this->responseAccessRefusal = $refusal;
		$this->responseErrorHistoryWritten = $historyWritten;
		$this->responseMappedError = $mappedError;
		try
		{
			$this->onResponseError($message, $status);
		}
		finally
		{
			$this->responseAccessRefusal = null;
			$this->responseErrorHistoryWritten = false;
			$this->responseMappedError = null;
		}
	}

	/**
	 * Returns authorization header.
	 *
	 * @return string
	 */
	protected function getAuthorizationHeader(): string
	{
		return '';
	}

	/**
	 * Returns Completions url.
	 *
	 * @return string
	 */
	protected function getCompletionsUrl(): string
	{
		return '';
	}

	/**
	 * Returns completions url for queue from config or static const.
	 *
	 * @return string
	 */
	protected function getCompletionsQueueUrl(): string
	{
		$url = Config::getValue('queue_url');
		if (!empty($url))
		{
			return rtrim($url, '/');
		}

		return self::URL_COMPLETIONS_QUEUE_DEFAULT;
	}

	/**
	 * Returns completions url path for queue from static const.
	 *
	 * @return string
	 */
	protected function getCompletionsQueueUrlPath(): string
	{
		return self::URL_COMPLETIONS_QUEUE_PATH;
	}

	/**
	 * Makes request to AI Engine through the queue.
	 *
	 * @return void
	 */
	public function completionsInQueue(): void
	{
		if ($this->payload->shouldUseCache())
		{
			$this->setCache(true);
		}
		$params = $this->makeRequestParams();

		$http = $this->createHttpClient();
		$http->setHeader('Content-Type', 'application/json');
		$authHeader = BasicAuthToken::getAuthorizationHeader();
		if ($authHeader !== null)
		{
			$http->setHeader('Authorization', $authHeader);
		}

		$serviceClass = RequestContext\ContextHeaders::applyTo(
			$http,
			$this->resolveRequestContextCallType(),
			$this->getRequestContextFeature(),
			$this->getContext()->getUserId(),
		);

		// Assembled before the job exists, because the job is registered against it: the
		// receiver rejects a known rid carrying a new body, so identity may only be reused
		// when the whole body matches — not just its params. The callback urls are the one
		// part left out: they carry the rid, which is what registration is about to decide.
		$body = [
			'url' => $this->getCompletionsUrl(),
			'params' => $params,
			'authorization' => $this->getAuthorizationHeader(),
			'additionalHeaders' => $this->getAdditionalHeaders() ?? null,
		];
		if ($serviceClass->priority !== null)
		{
			// The class is not recomputed: the signed string and the applied number come from
			// one computation, so they cannot disagree. No number configured — no field at all,
			// because an empty field reads as zero, and zero is the top class on the receiver.
			$body['priority'] = $serviceClass->priority;
		}

		$this->queueJob = QueueJob::createWithinFromEngine($this, $this->queueJobTtl)->register($body);

		$url = $this->getCompletionsQueueUrl() . $this->getCompletionsQueueUrlPath();

		$cacheManager = new EngineResultCache($this->queueJob->getCacheHash());

		if ($this->isCache() && ($response = $cacheManager->getExists()))
		{
			// The request never goes out, so the row must not be left for the cleanup agent:
			// it would fail an already answered request and roll its charge back. Closed
			// before the result is delivered, because delivery runs the caller's callback.
			$this->queueJob->cancel();
			$this->onResponseSuccess($response, $cacheManager, true);

			return;
		}
		$body = [
			'callbackUrl' => $this->queueJob->getCallbackUrl(),
			'errorCallbackUrl' => $this->queueJob->getErrorCallbackUrl(),
		] + $body;

		$this->queueJob->beginRepeatedRequest();
		try
		{
			$response = $http->post($url, json_encode($body));
		}
		catch (\Throwable $exception)
		{
			$this->queueJob->abortRepeatedRequest();

			throw $exception;
		}

		// A transport failure is not a refusal: the request never reached the receiver, so there
		// is no status to read. Keeping the two apart is the whole point of this log line.
		$status = $response === false ? null : (int)$http->getStatus();
		$receiverStatus = RequestContext\ReceiverStatus::fromHttpStatus($status);
		if ($status !== null && !$receiverStatus->isAccepted())
		{
			RequestContext\ContextHeaders::log(
				$receiverStatus->getLogLevel(),
				'queue request not accepted: ' . $receiverStatus->getReason(),
				['status' => $status, 'feature' => $this->getRequestContextFeature()],
			);
		}

		if ($status === self::HTTP_STATUS_OK)
		{
			$this->queueJob->confirmRepeatedRequestSent();
			if (is_callable($this->onSuccessCallback))
			{
				call_user_func(
					$this->onSuccessCallback,
					new Result(true, ''),
					$this->queueJob->getHash(),
				);
			}
		}
		else
		{
			$refusal = RequestContext\AccessRefusal::fromHttpResponse($status ?? 0, $response);
			$companyQuota = $refusal !== null && $refusal->isQuota() && !$refusal->isUserLimit()
				&& $this->getCompanyQuotaMode()->isCompany();
			if ($status === null)
			{
				$this->queueJob->abortRepeatedRequest();
			}
			else
			{
				$this->queueJob->failRejectedRequest($companyQuota ? json_decode($response, true) : null);
			}
			if (is_callable($this->onErrorCallback))
			{
				$error = $http->getError();

				$message = 'Unknown error';
				$code    = '';

				if (is_array($error) && !empty($error))
				{
					$code    = (string)array_key_first($error);
					$message = (string)$error[$code];
				}
				elseif (is_string($error) && $error !== '')
				{
					$message = $error;
				}

				$mappedError = $companyQuota ? $this->queueJob->getError() : null;
				$this->onResponseAccessRefusal($message, $code, $refusal, $mappedError !== null, $mappedError);
			}
		}
	}

	/**
	 * Kind of call this engine makes, as the receiver's service class understands it.
	 *
	 * The queue serves a mix of consumers — an interactive copilot next to mail classification
	 * and stream analytics — so the module id says nothing about urgency. What separates them
	 * is whether anyone is waiting: a background run has no portal user behind it.
	 */
	protected function resolveRequestContextCallType(): RequestContext\CallType
	{
		return $this->getContext()->getUserId() > 0
			? RequestContext\CallType::Interactive
			: RequestContext\CallType::Background;
	}

	/**
	 * Product label of the request: the consuming module together with the scenario behind
	 * the call, so that the receiver's breakdown shows not just which part of the product
	 * the load comes from, but which of its calls.
	 */
	protected function getRequestContextFeature(): string
	{
		$mode = $this->getCompanyQuotaMode();

		return $mode->usesExternalQuota()
			? RequestContext\OutboundFeature::fromContext($this->getContext(), $mode)
			: RequestContext\FeatureTag::fromContext($this->getContext())->value;
	}

	/**
	 * Return additional headers for specific engines(like yandex)
	 *
	 * @return array|null
	 */
	protected function getAdditionalHeaders(): ?array
	{
		return null;
	}

	/**
	 *  Returns only necessary parameters to make request to AI engine
	 *
	 * @param array $postParams
	 * @return array
	 */
	protected function makeRequestParams(array $postParams = []): array
	{
		if (empty($postParams))
		{
			$postParams = $this->getPostParams();
			$postParams = array_merge($this->getParameters(), $postParams);
		}

		$returnArray = [
			'model' => $postParams['model'] ?? $this->getSystemParameters()['model'],
			'temperature' => $postParams['temperature'] ?? static::TEMPERATURE,
			'messages' => $postParams['messages'] ?? $this->getPostParams()['messages'],
		];

		if (isset($postParams['reasoning_effort']))
		{
			if ($this->supportsReasoning())
			{
				$returnArray['reasoning_effort'] = $postParams['reasoning_effort'];
				$this->reasoningMode = true;
			}
		}

		if (isset($postParams['max_tokens']))
		{
			$returnArray['max_tokens'] = $postParams['max_tokens'];
		}

		if (isset($postParams['response_format']))
		{
			$returnArray['response_format'] = $postParams['response_format'];
		}

		return $returnArray;
	}

	/**
	 * Returns true if current Engine must use limits.
	 *
	 * @return bool
	 */
	public function checkLimits(): bool
	{
		return true;
	}

	/**
	 * Checks that current Engine is available in the current tariff.
	 *
	 * @return bool
	 */
	public function inTariff(): bool
	{
		return Bitrix24::isFeatureEnabled(static::FEATURE_CODE);
	}

	/**
	 * Returns Agreement if current Engine has it, null otherwise.
	 *
	 * @return Agreement|null
	 */
	public function getAgreement(): ?Agreement
	{
		if ($this->shouldSkipAgreement)
		{
			return null;
		}

		return Agreement::get(static::AGREEMENT_CODE);
	}

	/**
	 * Skips User Agreement: getAgreement() returns null, so the Engine agreement check passes
	 * (on box; on cloud \Bitrix\AI\Engine::isAvailableByAgreement() checks a feature and ignores the skip).
	 * Does not bypass the BitrixGPT agreement check.
	 * Acceptance is not recorded for the Context's user.
	 *
	 * @return void
	 */
	public function skipAgreement(): void
	{
		$this->shouldSkipAgreement = true;
	}

	public function shouldSkipAgreement(): bool
	{
		return $this->shouldSkipAgreement;
	}

	/**
	 * Returns true, if Engine has required Quality.
	 *
	 * @param Quality $quality
	 * @return bool
	 */
	public function hasQuality(Quality $quality): bool
	{
		return false;
	}

	/**
	 * Check if Engine recommended to use for Quality
	 *
	 * @param Quality|null $quality
	 * @return bool
	 */
	public function isPreferredForQuality(?Quality $quality = null): bool
	{
		return false;
	}

	public function supportsReasoning(): bool
	{
		return $this->hasQuality(new Quality(['reasoning']));
	}

	/**
	 * Return cache state
	 *
	 * @return bool
	 */
	public function isCache(): bool
	{
		return $this->cache;
	}

	/**
	 * Set cache state for request
	 *
	 * @param bool $cache
	 *
	 * @return void
	 */
	public function setCache(bool $cache): void
	{
		$this->cache = $cache;
	}

	public function setResponseJsonMode(bool $enable): void
	{
		$quality = new Quality(['json_response_mode']);
		$this->isModeResponseJson = $this->hasQuality($quality) && $enable;
		if ($this->isModeResponseJson)
		{
			$this->responseFormat = ResponseFormat::JSON;
		}
	}

	public function getResponseJsonMode(): bool
	{
		return $this->isModeResponseJson;
	}

	public function setResponseFormat(ResponseFormat $mode): void
	{
		$this->setResponseJsonMode($mode === ResponseFormat::JSON);
		if (($mode === ResponseFormat::JSON) && $this->isModeResponseJson)
		{
			return;
		}
		$this->responseFormat = $mode;
	}

	public function getResponseFormat(): ?ResponseFormat
	{
		if ($this->isModeResponseJson)
		{
			return ResponseFormat::JSON;
		}

		return $this->getContext()->getResponseFormat();
	}

	/**
	 * Set reasoning mode.
	 *
	 * @param bool $enable
	 *
	 * @return void
	 */
	public function setReasoningMode(bool $enable): void
	{
		$this->reasoningMode = $this->supportsReasoning() && $enable;
	}

	/**
	 * Check if reasoning mode is enabled.
	 *
	 * @return bool
	 */
	public function isReasoningEnabled(): bool
	{
		return $this->reasoningMode;
	}

	protected function restoreReplacements(mixed $value): mixed
	{
		$processedReplacements = $this->getPayload()?->getProcessedReplacements();
		if ($processedReplacements && \is_string($value))
		{
			$value = strtr($value, array_flip($processedReplacements));
		}

		return $value;
	}

	protected function getImgService(): ImageService
	{
		if (!isset($this->imageService))
		{
			$this->imageService = ServiceLocator::getInstance()->get(ImageService::class);
		}

		return $this->imageService;
	}
}
