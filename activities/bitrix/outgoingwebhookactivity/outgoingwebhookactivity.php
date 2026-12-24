<?php

declare(strict_types=1);

use Bitrix\Bizproc\Activity\BaseActivity;
use Bitrix\Bizproc\Activity\PropertiesDialog;
use Bitrix\Bizproc\Controller\WebhookCallback;
use Bitrix\Bizproc\FieldType;
use Bitrix\Bizproc\Integration\Rest\OAuthServiceRegistrar;
use Bitrix\Bizproc\Public\Activity\Interface\NodeFailureReporter;
use Bitrix\Bizproc\Public\Activity\Mixins\NodeFailureReporting;
use Bitrix\Main\Application;
use Bitrix\Main\Error;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Result;
use Bitrix\Main\Security\Random;
use Bitrix\Main\Web\Uri;

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

/**
 * @property-write string Title
 * @property-write string Url
 * @property-write array QueryParams
 * @property-write array BodyParams
 * @property-write int Timeout
 * @property-write string ErrorBehaviour
 * @property-write string EVENT_ID
 * @property-write string ResponseBody
 * @property-write string ErrorMessage
 */
class CBPOutgoingWebHookActivity extends BaseActivity implements
	IBPConfigurableActivity,
	IBPEventActivity,
	IBPActivityExternalEventListener,
	NodeFailureReporter
{
	use NodeFailureReporting;

	private const ERROR_BEHAVIOUR_CONTINUE = 'continue';
	private const ERROR_BEHAVIOUR_STOP = 'stop';

	public const TIMEOUT_DEFAULT = 10;
	public const TIMEOUT_MIN = 1;
	public const TIMEOUT_MAX = 30;

	public const RESPONSE_BODY_LENGTH_MAX = WebhookCallback::RESPONSE_BODY_LENGTH_MAX;

	/** The queue service answers the portal itself, so the wait outlives the request timeout. */
	private const CALLBACK_WAIT_EXTRA = 60;

	private const PAIR_PROPERTIES = ['QueryParams', 'BodyParams'];

	/** The queue worker refuses an empty body, so the node always carries this field of its own. */
	private const WORKFLOW_TEMPLATE_ID_FIELD = 'workflow_template_id';

	/** The only refusal of the queueing the author can lift by editing the settings of the node. */
	private const SERVER_ERROR_WRONG_URL = 'WEBHOOK_WRONG_URL';

	protected static $requiredModules = ['rest'];

	protected int $subscriptionId = 0;

	public function __construct($name)
	{
		parent::__construct($name);

		$this->arProperties = [
			'Title' => '',
			'Url' => '',
			'QueryParams' => [],
			'BodyParams' => [],
			'Timeout' => self::TIMEOUT_DEFAULT,
			'ErrorBehaviour' => self::ERROR_BEHAVIOUR_CONTINUE,

			'EVENT_ID' => '',
			'ResponseBody' => '',
			'ErrorMessage' => '',
		];

		$this->setPropertiesTypes([
			'Title' => ['Type' => FieldType::STRING],
			'Url' => ['Type' => FieldType::STRING],
			'Timeout' => ['Type' => FieldType::INT],
			'ErrorBehaviour' => ['Type' => FieldType::STRING],
			'ResponseBody' => ['Type' => FieldType::STRING],
			'ErrorMessage' => ['Type' => FieldType::STRING],
		]);
	}

	protected function reInitialize()
	{
		parent::reInitialize();

		$this->setProperty('EVENT_ID', '');
		$this->setProperty('ResponseBody', '');
		$this->setProperty('ErrorMessage', '');
	}

	public function execute()
	{
		if (!static::checkModules())
		{
			return \CBPActivityExecutionStatus::Closed;
		}

		$this->prepareProperties();

		$errorCollection = $this->checkProperties();
		if (!$errorCollection->isEmpty())
		{
			$this->failRequestWithErrors(...$errorCollection->getValues());

			return \CBPActivityExecutionStatus::Closed;
		}

		$url = $this->resolveRequestUrl();
		if ($url === null)
		{
			$this->failRequest('BPOWH_ERROR_URL');

			return \CBPActivityExecutionStatus::Closed;
		}

		if (!$this->ensureServiceRegistered())
		{
			$this->failRequest('BPOWH_ERROR_SERVICE');

			return \CBPActivityExecutionStatus::Closed;
		}

		$eventId = Random::getString(32, true);

		$this->setProperty('EVENT_ID', $eventId);
		$this->logDebug();
		$this->subscribe($this);

		$this->publishRequest([
			'URL' => $url,
			'BODY' => $this->collectBody(),
			'URL_RESPONSE' => WebhookCallback::getCallbackUrl(
				$this->getWorkflowInstanceId(),
				$this->name,
				$eventId,
			),
			'TIME_OUT' => $this->resolveTimeout(),
		], $eventId);

		return \CBPActivityExecutionStatus::Executing;
	}

	/** Publish after the workflow state is saved. */
	protected function publishRequest(array $request, string $eventId): void
	{
		$workflowId = $this->getWorkflowInstanceId();
		Application::getInstance()->addBackgroundJob(
			fn() => $this->queueRequest($request, $eventId, $workflowId),
			[],
			Application::JOB_PRIORITY_LOW,
		);
	}

	protected function queueRequest(array $request, string $eventId, string $workflowId): void
	{
		try
		{
			$response = $this->sendRequest($request);
		}
		catch (\Throwable $exception)
		{
			$this->reportQueueRefusal($workflowId, $eventId, '');
			Application::getInstance()->getExceptionHandler()->writeToLog($exception);

			return;
		}

		if (!static::isQueued($response))
		{
			$this->reportQueueRefusal($workflowId, $eventId, static::extractServerError($response));
		}
	}

	protected function reportQueueRefusal(string $workflowId, string $eventId, string $serverError): void
	{
		$errors = [];
		\CBPDocument::SendExternalEvent(
			$workflowId,
			$this->name,
			[
				'EVENT_ID' => $eventId,
				'QUEUE_ERROR' => $serverError,
			],
			$errors,
		);
	}

	protected function ensureServiceRegistered(): bool
	{
		return OAuthServiceRegistrar::ensureRegistered();
	}

	protected function sendRequest(array $request)
	{
		return \Bitrix\Rest\OAuthService::getEngine()->getClient()->sendWebHookRequest($request);
	}

	public function subscribe(IBPActivityExternalEventListener $eventHandler)
	{
		$schedulerService = $this->workflow->GetService('SchedulerService');
		$this->subscriptionId = $schedulerService->SubscribeOnTime(
			$this->workflow->GetInstanceId(),
			$this->name,
			time() + $this->resolveTimeout() + self::CALLBACK_WAIT_EXTRA,
		);

		$this->workflow->AddEventHandler($this->name, $eventHandler);
	}

	public function unsubscribe(IBPActivityExternalEventListener $eventHandler)
	{
		if ($this->subscriptionId > 0)
		{
			$schedulerService = $this->workflow->GetService('SchedulerService');
			$schedulerService->UnSubscribeOnTime($this->subscriptionId);
			$this->subscriptionId = 0;
		}

		$this->setProperty('EVENT_ID', '');
		$this->workflow->RemoveEventHandler($this->name, $eventHandler);
	}

	public function onExternalEvent($eventParameters = [])
	{
		if ($this->executionStatus === \CBPActivityExecutionStatus::Closed)
		{
			return;
		}

		$eventParameters = (array)$eventParameters;

		if (($eventParameters['SchedulerService'] ?? null) === 'OnAgent')
		{
			$this->closeWithFailure('BPOWH_ERROR_TIMEOUT');

			return;
		}

		$eventId = \CBPHelper::stringify($this->EVENT_ID);
		if ($eventId === '' || $eventId !== \CBPHelper::stringify($eventParameters['EVENT_ID'] ?? null))
		{
			return;
		}

		if (array_key_exists('QUEUE_ERROR', $eventParameters))
		{
			$queueError = \CBPHelper::stringify($eventParameters['QUEUE_ERROR']);

			match ($queueError)
			{
				self::SERVER_ERROR_WRONG_URL => $this->closeWithFailure('BPOWH_ERROR_URL_FORBIDDEN'),
				'' => $this->closeWithFailure('BPOWH_ERROR_QUEUE'),
				default => $this->closeWithFailure('BPOWH_ERROR_QUEUE_DETAILED', ['#CODE#' => $queueError]),
			};

			return;
		}

		$response = is_array($eventParameters['RESPONSE'] ?? null) ? $eventParameters['RESPONSE'] : [];

		if (($response['ok'] ?? null) !== true)
		{
			$serverError = \CBPHelper::stringify($response['error'] ?? null);

			$this->closeWithFailure(
				$serverError === '' ? 'BPOWH_ERROR_RESPONSE' : 'BPOWH_ERROR_RESPONSE_DETAILED',
				['#ERROR#' => $serverError],
			);

			return;
		}

		$this->setProperty(
			'ResponseBody',
			WebhookCallback::truncateResponseBody(\CBPHelper::stringify($response['answer'] ?? null)),
		);
		$this->logDebug();

		$this->unsubscribe($this);
		$this->workflow->CloseActivity($this);
	}

	public function cancel()
	{
		$this->unsubscribe($this);

		return \CBPActivityExecutionStatus::Closed;
	}

	private function closeWithFailure(string $messageId, array $replacements = []): void
	{
		$this->unsubscribe($this);
		$this->failRequest($messageId, $replacements);
		$this->workflow->CloseActivity($this);
	}

	private function failRequest(string $messageId, array $replacements = []): void
	{
		$this->failRequestWithErrors(new Error(Loc::getMessage($messageId, $replacements) ?? '', $messageId));
	}

	/** The first error is the failure of the node, the others reach the journal as ordinary records. */
	private function failRequestWithErrors(Error ...$errors): void
	{
		foreach ($errors as $error)
		{
			$this->fail($error);
		}
		$this->logDebug();

		if ($this->resolveErrorBehaviour() === self::ERROR_BEHAVIOUR_STOP)
		{
			throw new CBPInvalidOperationException(\CBPHelper::stringify($this->ErrorMessage));
		}
	}

	protected function getShownFailureCodes(): array
	{
		return [
			'BPOWH_ERROR_URL',
			'BPOWH_ERROR_SERVICE',
			'BPOWH_ERROR_TIMEOUT',
			'BPOWH_ERROR_URL_FORBIDDEN',
			'BPOWH_ERROR_QUEUE',
			'BPOWH_ERROR_RESPONSE',
		];
	}

	protected function getFailureMessage(): string
	{
		return Loc::getMessage('BPOWH_NODE_REQUEST_FAILED') ?? 'Could not complete webhook request';
	}

	private static function isQueued(mixed $response): bool
	{
		return is_array($response) && ($response['result'] ?? false) === true;
	}

	private static function extractServerError(mixed $response): string
	{
		return is_array($response) ? \CBPHelper::stringify($response['error'] ?? null) : '';
	}

	private function resolveRequestUrl(): ?string
	{
		$url = $this->prepareUrl();

		return $url === null ? null : $this->appendQuery($url, $this->QueryParams);
	}

	private function prepareUrl(): ?string
	{
		$url = $this->Url;
		if (is_array($url))
		{
			$url = \CBPHelper::flatten($url)[0] ?? null;
		}

		$url = trim(\CBPHelper::stringify($url));
		if (\CBPHelper::isEmptyValue($url))
		{
			return null;
		}

		$urlData = parse_url($url);
		if (!is_array($urlData))
		{
			return null;
		}

		$scheme = mb_strtolower((string)($urlData['scheme'] ?? ''));
		if ($scheme !== 'http' && $scheme !== 'https')
		{
			return null;
		}

		$host = (string)($urlData['host'] ?? '');
		if ($host === '' || mb_strpos($host, '.') <= 0)
		{
			return null;
		}

		$target = $scheme . '://';
		if (isset($urlData['user']) || isset($urlData['pass']))
		{
			$target .= (string)($urlData['user'] ?? '');
			if (isset($urlData['pass']))
			{
				$target .= ':' . $urlData['pass'];
			}
			$target .= '@';
		}

		$target .= $host;
		if (isset($urlData['port']))
		{
			$target .= ':' . (int)$urlData['port'];
		}

		if (isset($urlData['path']))
		{
			$target .= self::escapeRequestLine((string)$urlData['path']);
		}

		if (isset($urlData['query']))
		{
			$target .= '?' . self::escapeRequestLine((string)$urlData['query']);
		}

		if (isset($urlData['fragment']))
		{
			$target .= '#' . self::escapeRequestLine((string)$urlData['fragment']);
		}

		return $target;
	}

	/** A request line carries neither a space nor a control character, everything else is kept as written. */
	private static function escapeRequestLine(string $part): string
	{
		return preg_replace_callback('/[\x00-\x20\x7F]/', static fn(array $match) => rawurlencode($match[0]), $part);
	}

	private function appendQuery(string $url, $queryParams): string
	{
		$query = [];
		foreach (self::collectPairs($queryParams) as [$name, $value])
		{
			$query[] = rawurlencode($name) . '=' . rawurlencode($value);
		}

		if (!$query)
		{
			return $url;
		}

		[$target, $fragment] = array_pad(explode('#', $url, 2), 2, null);
		$target .= (str_contains($target, '?') ? '&' : '?') . implode('&', $query);

		return $fragment === null ? $target : $target . '#' . $fragment;
	}

	/** @return list<array{NAME: string, VALUE: string}> */
	private function collectBody(): array
	{
		$body = [[
			'NAME' => self::WORKFLOW_TEMPLATE_ID_FIELD,
			'VALUE' => (string)$this->getWorkflowTemplateId(),
		]];

		foreach (self::collectPairs($this->BodyParams) as [$name, $value])
		{
			if (trim($name) === self::WORKFLOW_TEMPLATE_ID_FIELD)
			{
				continue;
			}

			$body[] = ['NAME' => $name, 'VALUE' => $value];
		}

		return $body;
	}

	/** @return list<array{string, string}> */
	private static function collectPairs($pairs): array
	{
		$collected = [];

		foreach ((array)$pairs as $pair)
		{
			if (!is_array($pair))
			{
				continue;
			}

			$name = \CBPHelper::stringify($pair['NAME'] ?? null);
			if (\CBPHelper::isEmptyValue($name))
			{
				continue;
			}

			$collected[] = [$name, \CBPHelper::stringify($pair['VALUE'] ?? null)];
		}

		return $collected;
	}

	private function resolveErrorBehaviour(): string
	{
		return \CBPHelper::stringify($this->ErrorBehaviour) === self::ERROR_BEHAVIOUR_STOP
			? self::ERROR_BEHAVIOUR_STOP
			: self::ERROR_BEHAVIOUR_CONTINUE
		;
	}

	private function resolveTimeout(): int
	{
		$timeout = (int)$this->Timeout;
		if ($timeout <= 0)
		{
			$timeout = self::TIMEOUT_DEFAULT;
		}

		return min(self::TIMEOUT_MAX, max(self::TIMEOUT_MIN, $timeout));
	}

	private static function hidePasswordOfUrl(string $url): string
	{
		$uri = new Uri($url);

		return $uri->getPass() === '' ? $url : $uri->setPass('')->getLocator();
	}

	private function logDebug(): void
	{
		if (!$this->workflow?->isDebug())
		{
			return;
		}

		$debugInfo = $this->getDebugInfo(
			[
				'Url' => static::hidePasswordOfUrl(\CBPHelper::stringify($this->Url)),
				'BodyParams' => implode(
					"\n",
					array_map(
						static fn(array $pair): string => $pair[0] . ' = ' . $pair[1],
						self::collectPairs($this->BodyParams),
					),
				),
				'Timeout' => $this->resolveTimeout(),
				'ErrorBehaviour' => $this->resolveErrorBehaviour(),
			],
			[
				'Url' => [
					'Name' => Loc::getMessage('BPOWH_FIELD_URL') ?? '',
					'Type' => FieldType::STRING,
				],
				'BodyParams' => [
					'Name' => Loc::getMessage('BPOWH_BODY_PARAMS_NAME') ?? '',
					'Type' => FieldType::TEXT,
				],
				'Timeout' => [
					'Name' => Loc::getMessage('BPOWH_FIELD_TIMEOUT') ?? '',
					'Type' => FieldType::INT,
				],
				'ErrorBehaviour' => [
					'Name' => Loc::getMessage('BPOWH_FIELD_ERROR_BEHAVIOUR') ?? '',
					'Type' => FieldType::SELECT,
					'Options' => static::getErrorBehaviourOptions(),
				],
			]
		);

		$debugInfo += $this->getDebugInfo(
			[
				'ResponseBody' => \CBPHelper::stringify($this->ResponseBody),
				'ErrorMessage' => \CBPHelper::stringify($this->ErrorMessage),
			],
			[
				'ResponseBody' => [
					'Name' => Loc::getMessage('BPOWH_RESULT_BODY') ?? '',
					'Type' => FieldType::STRING,
				],
				'ErrorMessage' => [
					'Name' => Loc::getMessage('BPOWH_RESULT_ERROR') ?? '',
					'Type' => FieldType::STRING,
				],
			]
		);

		$this->writeDebugInfo($debugInfo);
	}

	public static function getPropertiesMap(array $documentType, array $context = []): array
	{
		$properties = is_array($context['Properties'] ?? null) ? $context['Properties'] : [];

		$errorBehaviour = [
			'Name' => Loc::getMessage('BPOWH_FIELD_ERROR_BEHAVIOUR') ?? '',
			'FieldName' => 'error_behaviour',
			'Type' => FieldType::CUSTOM,
			'ValueType' => FieldType::SELECT,
			'Required' => false,
			'Default' => self::ERROR_BEHAVIOUR_CONTINUE,
			'Options' => static::getErrorBehaviourOptions(),
		];

		return [
			'Url' => [
				'Name' => Loc::getMessage('BPOWH_FIELD_URL') ?? '',
				'FieldName' => 'url',
				'Type' => FieldType::STRING,
				'Required' => true,
				'AllowSelection' => true,
			],
			'QueryParams' => [
				'Name' => Loc::getMessage('BPOWH_QUERY_PARAMS_NAME') ?? '',
				'FieldName' => 'query_params',
				'Type' => FieldType::CUSTOM,
				'ShowFieldLabel' => false,
				'CustomType' => 'webhookParams',
				'Required' => false,
				'AllowSelection' => true,
				'Sensitive' => true,
				'Options' => [
					'fieldName' => 'query_params',
					'documentType' => $documentType,
					'addRowCaption' => Loc::getMessage('BPOWH_QUERY_PARAMS_ADD') ?? '',
					'fieldErrorCaption' => Loc::getMessage('BPOWH_FIELD_RENDER_ERROR') ?? '',
					'nameColumnCaption' => Loc::getMessage('BPOWH_QUERY_PARAMS_COLUMN_NAME') ?? '',
					'valueColumnCaption' => Loc::getMessage('BPOWH_PAIR_COLUMN_VALUE') ?? '',
				],
			],
			'BodyParams' => [
				'Name' => Loc::getMessage('BPOWH_BODY_PARAMS_NAME') ?? '',
				'Description' => Loc::getMessage('BPOWH_BODY_PARAMS_DESCRIPTION') ?? '',
				'FieldName' => 'body_params',
				'Type' => FieldType::CUSTOM,
				'ShowFieldLabel' => false,
				'CustomType' => 'webhookParams',
				'Required' => false,
				'AllowSelection' => true,
				'Sensitive' => true,
				'Options' => [
					'fieldName' => 'body_params',
					'documentType' => $documentType,
					'addRowCaption' => Loc::getMessage('BPOWH_BODY_PARAMS_ADD') ?? '',
					'fieldErrorCaption' => Loc::getMessage('BPOWH_FIELD_RENDER_ERROR') ?? '',
					'nameColumnCaption' => Loc::getMessage('BPOWH_BODY_PARAMS_COLUMN_NAME') ?? '',
					'valueColumnCaption' => Loc::getMessage('BPOWH_PAIR_COLUMN_VALUE') ?? '',
				],
			],
			'Timeout' => [
				'Name' => Loc::getMessage('BPOWH_FIELD_TIMEOUT') ?? '',
				'FieldName' => 'timeout',
				'Type' => FieldType::CUSTOM,
				'ShowFieldLabel' => false,
				'ValueType' => FieldType::INT,
				'CustomType' => 'webhookExtra',
				'Required' => false,
				'Default' => self::TIMEOUT_DEFAULT,
				'Options' => [
					'fieldName' => 'timeout',
					'documentType' => $documentType,
					'sectionCaption' => Loc::getMessage('BPOWH_EXTRA_SECTION') ?? '',
					'defaultValue' => self::TIMEOUT_DEFAULT,
					'minValue' => self::TIMEOUT_MIN,
					'maxValue' => self::TIMEOUT_MAX,
					'pairedField' => static::describeRenderableField(
						$errorBehaviour,
						$properties['ErrorBehaviour'] ?? null,
					),
				],
			],
			'ErrorBehaviour' => $errorBehaviour,
		];
	}

	private static function describeRenderableField(array $property, mixed $value): array
	{
		return ['Type' => $property['ValueType'], 'Value' => $value] + $property;
	}

	public static function getPropertiesDialogMap(?PropertiesDialog $dialog = null): array
	{
		return static::getPropertiesMap($dialog ? $dialog->getDocumentType() : []);
	}

	protected static function extractPropertiesValues(PropertiesDialog $dialog, array $fieldsMap): Result
	{
		$result = parent::extractPropertiesValues($dialog, static::getValueExtractionMap($fieldsMap));
		if (!$result->isSuccess())
		{
			return $result;
		}

		$values = $result->getData();
		$currentValues = $dialog->getCurrentValues();

		foreach ($fieldsMap as $propertyKey => $fieldProperties)
		{
			$submittedValue = $currentValues[$fieldProperties['FieldName']] ?? null;

			if (in_array($propertyKey, self::PAIR_PROPERTIES, true))
			{
				$values[$propertyKey] = static::extractPairs($submittedValue);
			}
			elseif ($submittedValue === null && isset($fieldProperties['ValueType']))
			{
				$values[$propertyKey] = $fieldProperties['Default'] ?? null;
			}
		}

		return $result->setData($values);
	}

	private static function getValueExtractionMap(array $fieldsMap): array
	{
		$extractionMap = [];

		foreach ($fieldsMap as $propertyKey => $fieldProperties)
		{
			if (in_array($propertyKey, self::PAIR_PROPERTIES, true))
			{
				continue;
			}

			if (isset($fieldProperties['ValueType']))
			{
				$fieldProperties['Type'] = $fieldProperties['ValueType'];
				if (isset($fieldProperties['Options']['selectOptions']))
				{
					$fieldProperties['Options'] = $fieldProperties['Options']['selectOptions'];
				}
				unset($fieldProperties['CustomType']);
			}

			$extractionMap[$propertyKey] = $fieldProperties;
		}

		return $extractionMap;
	}

	private static function extractPairs(mixed $submittedValue): array
	{
		$submittedValue = is_array($submittedValue) ? $submittedValue : [];
		$names = is_array($submittedValue['name'] ?? null) ? $submittedValue['name'] : [];
		$values = is_array($submittedValue['value'] ?? null) ? $submittedValue['value'] : [];

		$pairs = [];
		foreach ($names as $index => $name)
		{
			$name = \CBPHelper::stringify($name);
			if (\CBPHelper::isEmptyValue($name))
			{
				continue;
			}

			$pairs[] = [
				'NAME' => $name,
				'VALUE' => \CBPHelper::stringify($values[$index] ?? ''),
			];
		}

		return $pairs;
	}

	private static function getErrorBehaviourOptions(): array
	{
		return [
			self::ERROR_BEHAVIOUR_CONTINUE => Loc::getMessage('BPOWH_ERROR_BEHAVIOUR_CONTINUE') ?? '',
			self::ERROR_BEHAVIOUR_STOP => Loc::getMessage('BPOWH_ERROR_BEHAVIOUR_STOP') ?? '',
		];
	}

	protected static function getFileName(): string
	{
		return __FILE__;
	}
}
