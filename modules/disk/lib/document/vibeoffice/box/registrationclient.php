<?php

declare(strict_types=1);

namespace Bitrix\Disk\Document\Vibeoffice\Box;

use Bitrix\Disk\Document\OnlyOffice;
use Bitrix\Disk\Document\Vibeoffice\Webhook\SignatureStatus;
use Bitrix\Disk\Document\Vibeoffice\Webhook\SignatureV2;
use Bitrix\Disk\Internal\Service\Environment;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Engine\UrlManager;
use Bitrix\Main\Error;
use Bitrix\Main\ModuleManager;
use Bitrix\Main\Result;
use Bitrix\Main\Web\Http\Response;
use Bitrix\Main\Web\HttpClient;
use Bitrix\Main\Web\Json;
use Bitrix\Main\Web\Uri;
use Closure;
use Psr\Log\NullLogger;
use Throwable;

final class RegistrationClient extends OnlyOffice\Cloud\BaseSender
{
	private const ERROR_CODES = [
		'tariff_restriction', 'demo_restriction', 'domain_verification', 'vibeoffice_not_admitted',
		'vibeoffice_tariff_restriction', 'vibeoffice_domain_verification', 'vibeoffice_domain_confirmation_required',
		'vibeoffice_restore_required', 'vibeoffice_unknown_key', 'vibeoffice_confirm_incomplete',
		'vibeoffice_operation_in_progress', 'vibeoffice_platform_unavailable',
		'vibeoffice_http_not_allowed', 'vibeoffice_protocol_unsupported',
		'vibeoffice_retry_later', 'vibeoffice_cloud_zone_disabled', 'vibeoffice_cloud_environment_disabled',
	];
	private const PLATFORM_CODES = [
		'unauthorized', 'rate_limited', 'internal', 'validation',
		'unknown_host', 'unknown_key', 'host_exists', 'no_webhook_url',
	];
	private const PROBE_REASONS = [
		'http_status', 'egress_blocked', 'timeout', 'dns', 'tls', 'connect', 'probe_unknown',
	];
	private string $operation = 'connect';
	private ?string $tempSecretStored = null;
	private float $requestStarted = 0.0;
	private ?int $secretHeaderMs = null;
	private string $secretStore = 'no_header';

	public function __construct(string $serviceUrl, private readonly ?Closure $httpClientFactory = null)
	{
		parent::__construct($serviceUrl);
	}

	/** Ordinary Docs registration may create a client after domain verification. */
	public function registerDocuments(string $languageId, string $domain): Result
	{
		return $this->request('documents', 'registerClient', ['domain' => $domain, 'languageId' => $languageId]);
	}

	/** Looks up a previously registered Docs client after the ordinary domain challenge. */
	public function findRegisteredClient(string $languageId, string $domain): Result
	{
		return $this->request('findRegisteredClient', 'findRegisteredClient', ['domain' => $domain, 'languageId' => $languageId]);
	}

	/** Connects a box using the current readable key, if present. */
	public function connect(string $languageId, ?string $keyId, string $initiator = 'admin', ?string $domain = null, ?array $expectedBinding = null): Result
	{
		return $this->register('connect', $languageId, $keyId, $initiator, $domain, expectedBinding: $expectedBinding);
	}

	/** Reissues credentials after an administrator requests recovery. */
	public function restore(string $languageId, string $initiator = 'admin', ?string $domain = null, ?array $expectedBinding = null): Result
	{
		return $this->register('restore', $languageId, null, $initiator, $domain, expectedBinding: $expectedBinding);
	}

	/** Registers a cloud portal without an existing key. */
	public function cloudConnect(string $languageId, string $domain): Result
	{
		return $this->register('connect', $languageId, null, 'agent', $domain, true);
	}

	/** Reissues cloud credentials for the autoconnect agent. */
	public function cloudRestore(string $languageId, string $domain): Result
	{
		return $this->register('restore', $languageId, null, 'agent', $domain, true);
	}

	/** Confirms the issued key and probes the portal webhook. */
	public function confirm(string $clientId, string $keyId, string $initiator = 'admin'): Result
	{
		return $this->request('confirm', 'confirmVibeoffice', ['clientId' => $clientId, 'keyId' => $keyId]
			+ ($initiator === 'agent' ? ['vibeofficeInitiator' => 'agent', 'diskVersion' => ModuleManager::getVersion('disk')] : []));
	}

	public function connectionState(string $clientId, ?string $diskVersion = null): Result
	{
		return $this->request('connectionState', 'vibeofficeConnectionState', [
			'clientId' => $clientId, 'diskVersion' => $diskVersion,
		]);
	}

	public function reportAutoconnect(string $clientId, string $stage, string $code, int $attempts, ?string $diskVersion = null): Result
	{
		return $this->request('reportAutoconnect', 'vibeofficeAutoconnectReport', [
			'clientId' => $clientId, 'stage' => $stage, 'code' => $code, 'attempts' => $attempts, 'diskVersion' => $diskVersion,
		]);
	}

	/** Issues the next API key without replacing the webhook secret. */
	public function rotate(string $clientId, string $keyId): Result
	{
		return $this->request('rotate', 'rotateVibeofficeKey', ['clientId' => $clientId, 'keyId' => $keyId]);
	}

	public function webhookSignatureStatus(string $clientId, string $keyId): Result
	{
		return $this->request('webhookSignatureStatus', 'webhookSignatureStatus', [
			'clientId' => $clientId, 'keyId' => $keyId,
		]);
	}

	public function prepareWebhookSignatureV2(
		string $clientId, string $keyId, string $transitionId, int $expectedEpoch,
	): Result
	{
		return $this->request('prepareWebhookSignatureV2', 'prepareWebhookSignatureV2', [
			'clientId' => $clientId, 'keyId' => $keyId, 'transitionId' => $transitionId,
			'expectedEpoch' => $expectedEpoch,
		]);
	}

	public function finalizeWebhookSignatureV2(
		string $clientId, string $keyId, string $transitionId, int $epoch,
	): Result
	{
		return $this->request('finalizeWebhookSignatureV2', 'finalizeWebhookSignatureV2', [
			'clientId' => $clientId, 'keyId' => $keyId, 'transitionId' => $transitionId, 'epoch' => $epoch,
		]);
	}

	public function getHttpClientParameters(): array
	{
		$timeout = in_array($this->operation, ['connect', 'restore', 'cloudConnect', 'cloudRestore'], true) ? 45 : 40;

		return [
			'socketTimeout' => 10,
			'streamTimeout' => $timeout,
			'disableSslVerification' => false,
			'redirect' => false,
			'debugLevel' => 0,
			'curlLogFile' => '',
			'sendEvents' => false,
			'bodyLengthMax' => 65536,
		];
	}

	protected function buildHttpClient(): HttpClient
	{
		$parameters = $this->getHttpClientParameters();
		$httpClient = $this->httpClientFactory === null
			? new HttpClient($parameters)
			: ($this->httpClientFactory)($parameters)
		;
		$httpClient->setLogger(new NullLogger());
		$httpClient->setDebugLevel(0);
		$httpClient->shouldFetchBody(function (Response $response): bool {
			$tempSecret = $response->getHeadersCollection()->get('X-Temp-Secret');
			if ($tempSecret)
			{
				$this->secretHeaderMs = (int)((microtime(true) - $this->requestStarted) * 1000);
				$this->secretStore = 'failed';
				(new OnlyOffice\Configuration())->storeTempSecretForDomainVerification($tempSecret);
				$this->tempSecretStored = (string)$tempSecret;
				$this->secretStore = 'ok';
			}

			return true;
		});

		return $httpClient;
	}

	protected function createAnswerForJsonResponse($queryResult, $response, $errors, $status): Result
	{
		if (!$queryResult || (int)$status !== 200 || !is_string($response) || $response === '')
		{
			return $this->unavailable();
		}
		try
		{
			$payload = Json::decode($response);
		}
		catch (Throwable)
		{
			return $this->unavailable();
		}
		if (!is_array($payload))
		{
			return $this->unavailable();
		}
		if (($payload['status'] ?? null) === 'error')
		{
			return $this->errors($payload['errors'] ?? null);
		}
		if (in_array($this->operation, ['documents', 'findRegisteredClient'], true))
		{
			// Both Docs routes use a lazy response containing {data: ...} after domain verification.
			if (!empty($payload['errors']))
			{
				return $this->errors($payload['errors']);
			}
			if ((array_key_exists('status', $payload) && $payload['status'] !== 'success') || !is_array($payload['data'] ?? null))
			{
				return $this->unavailable();
			}

			$lookup = $this->operation === 'findRegisteredClient';
			if ($lookup)
			{
				if (!is_bool($payload['data']['found'] ?? null)) { return $this->unavailable(); }
				if (!$payload['data']['found']) { return (new Result())->setData(['found' => false]); }
			}
			$result = $this->registrationData($payload['data'], true);
			if ($lookup && $result->isSuccess()) { $result->setData(['found' => true] + $result->getData()); }
			return $result;
		}
		if (($payload['status'] ?? null) !== 'success' || !is_array($payload['data'] ?? null))
		{
			return $this->unavailable();
		}
		$data = $payload['data'];
		if (in_array($this->operation, ['webhookSignatureStatus', 'prepareWebhookSignatureV2',
			'finalizeWebhookSignatureV2'], true))
		{
			$status = SignatureStatus::validate($data['webhookSignature'] ?? null);

			return $status === null ? $this->unavailable()
				: (new Result())->setData(['webhookSignature' => $status]);
		}
		if ($this->operation === 'connectionState')
		{
			return $this->validConnectionState($data) ? (new Result())->setData($data) : $this->unavailable();
		}
		if ($this->operation === 'reportAutoconnect') { return new Result(); }
		$cloud = in_array($this->operation, ['cloudConnect', 'cloudRestore'], true);
		if (!array_key_exists('vibeoffice', $data))
		{
			if ($cloud)
			{
				return $this->unavailable();
			}

			return (new Result())->addError(new Error(
				'The document service must support Vibeoffice.', 'vibeoffice_service_outdated',
			));
		}
		$vibeoffice = $this->validateVibeoffice($data['vibeoffice'], $cloud);
		if ($vibeoffice === null)
		{
			return $this->unavailable();
		}
		if ($cloud)
		{
			if (!is_array($data['client'] ?? null) || !$this->isString($data['client']['clientId'] ?? null))
			{
				return $this->unavailable();
			}

			return (new Result())->setData([
				'client' => ['clientId' => $data['client']['clientId']],
				'vibeoffice' => $vibeoffice,
			]);
		}
		$result = $this->registrationData($data, false);
		if ($result->isSuccess())
		{
			$result->setData($result->getData() + ['vibeoffice' => $vibeoffice]);
		}

		return $result;
	}

	private function registrationData(array $data, bool $required): Result
	{
		$validated = [];
		foreach (['client' => ['clientId', 'secretKey', 'serverHost'], 'documentServer' => ['host']] as $key => $fields)
		{
			if (!$required && !array_key_exists($key, $data))
			{
				continue;
			}
			if (!is_array($data[$key] ?? null))
			{
				return $this->unavailable();
			}
			foreach ($fields as $field)
			{
				if (!$this->isString($data[$key][$field] ?? null))
				{
					return $this->unavailable();
				}
				$validated[$key][$field] = $data[$key][$field];
			}
		}

		return (new Result())->setData($validated);
	}

	public static function requestDomain(string $initiator = 'admin'): string
	{
		$domain = UrlManager::getInstance()->getHostUrl();
		return $initiator === 'agent' ? preg_replace('~^http://~', 'https://', $domain) : $domain;
	}

	private function register(
		string $mode, string $languageId, ?string $keyId, string $initiator = 'admin', ?string $domain = null,
		bool $cloud = false, ?array $expectedBinding = null,
	): Result
	{
		$parameters = [
			'domain' => $domain ?? self::requestDomain($initiator),
			'languageId' => $languageId,
			'type' => 'documents',
			'vibeoffice' => $expectedBinding === null ? 1 : 2,
			'vibeofficeMode' => $mode,
			'keyId' => $keyId,
			'diskVersion' => ModuleManager::getVersion('disk'),
			'webhookSignatureContract' => SignatureV2::CONTRACT_ID,
			'webhookSignatureSupported' => [1, 2],
		] + ($initiator === 'agent' ? ['vibeofficeInitiator' => 'agent'] : []);
		if ($expectedBinding !== null) { $parameters['expectedBinding'] = $expectedBinding; }
		if ($cloud)
		{
			unset($parameters['keyId']);
			$parameters['vibeofficeEnvironment'] = ServiceLocator::getInstance()
				->get(Environment::class)->getPortalEnvironment()
			;
		}

		$operation = $cloud ? 'cloud' . ucfirst($mode) : $mode;
		$result = $this->request($operation, 'registerClient', $parameters);
		if ($expectedBinding !== null && $result->getErrorCollection()->getErrorByCode('vibeoffice_protocol_unsupported') !== null)
		{
			// An older documentproxy issues credentials, or creates another host, before the caller can refuse it, even
			// for a connection with an existing key. Wait for a documentproxy that checks the binding first.
			return $this->unavailable();
		}
		return $result;
	}

	private function request(string $operation, string $action, array $parameters): Result
	{
		$this->operation = $operation;
		$this->tempSecretStored = null;
		$this->requestStarted = microtime(true);
		$this->secretHeaderMs = null;
		$this->secretStore = 'no_header';
		try
		{
			$result = $this->performRequest('documentproxy.Registration.' . $action, $parameters);
			$this->rememberDomainCheckFailure($operation, $result);

			return $result;
		}
		catch (Throwable)
		{
			if ($this->secretStore === 'failed')
			{
				// The secret came but could not be stored: the proxy will see "Empty secret." and needs to know why.
				$this->rememberDomainCheck($operation);
			}

			return $this->unavailable();
		}
		finally
		{
			// The proxy verifies the domain several times inside this request, so the secret lives till its end.
			if ($this->tempSecretStored !== null)
			{
				$ownSecret = $this->tempSecretStored;
				$this->tempSecretStored = null;
				try
				{
					(new OnlyOffice\Configuration())->resetTempSecretForDomainVerificationIfSame($ownSecret);
				}
				catch (\Throwable)
				{
					// A failing option write must not replace the registration result.
				}
			}
		}
	}

	/**
	 * A failed domain check leaves a note for the next one: the portal adds it to its "Empty secret." answer,
	 * so the proxy log shows whether the temporary secret reached the portal in time.
	 */
	private function rememberDomainCheckFailure(string $operation, Result $result): void
	{
		if ($result->getErrorCollection()->getErrorByCode('domain_verification') !== null)
		{
			$this->rememberDomainCheck($operation);
		}
	}

	private function rememberDomainCheck(string $operation): void
	{
		try
		{
			(new OnlyOffice\Configuration())->storeDomainCheckDiagnostics(
				$operation, $this->secretStore, $this->secretHeaderMs,
				(int)((microtime(true) - $this->requestStarted) * 1000),
			);
		}
		catch (Throwable)
		{
			// Diagnostics must never change the registration result.
		}
	}

	private function validConnectionState(array $data): bool
	{
		if (!is_bool($data['admitted'] ?? null) || !is_bool($data['platformAvailable'] ?? null)
			|| !array_key_exists('wave', $data) || ($data['wave'] !== null && (!is_int($data['wave']) || $data['wave'] < 0))
			|| !in_array($data['hostState'] ?? null, ['none', 'issued', 'confirmed'], true)
			|| !array_key_exists('keyId', $data) || ($data['keyId'] !== null && !$this->isString($data['keyId']))
			|| !array_key_exists('pendingCredentials', $data) || !$this->validTime($data['serverTime'] ?? null)
			|| (array_key_exists('domain', $data) && !$this->isString($data['domain'])))
		{
			return false;
		}
		$pending = $data['pendingCredentials'];
		if ($pending === null) { return true; }
		if (!is_array($pending) || !$this->isString($pending['serviceUrl'] ?? null)
			|| !$this->isString($pending['keyId'] ?? null) || !$this->isString($pending['reason'] ?? null)
			|| !$this->validTime($pending['issuedAt'] ?? null) || !$this->validTime($pending['expiresAt'] ?? null))
		{
			return false;
		}
		$uri = new Uri($pending['serviceUrl']);
		return $uri->getScheme() === 'https' && $uri->getHost() !== '' && $uri->getUserInfo() === ''
			&& $uri->getQuery() === '' && $uri->getFragment() === '';
	}

	private function validTime(mixed $value): bool
	{
		return is_string($value) && preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}[+-]\d{2}:\d{2}\z/D', $value) === 1
			&& \DateTimeImmutable::createFromFormat(DATE_ATOM, $value) !== false;
	}

	private function validateVibeoffice(mixed $value, bool $requireSecrets = false): ?array
	{
		if (!is_array($value) || !is_string($value['hostId'] ?? null)
			|| preg_match('/\A[a-z0-9][a-z0-9_-]{0,63}\z/D', $value['hostId']) !== 1
			|| !is_string($value['keyId'] ?? null)
			|| preg_match('/\A[A-Za-z0-9_-]{1,64}\z/D', $value['keyId']) !== 1
			|| !in_array($value['state'] ?? null, ['issued', 'confirmed'], true))
		{
			return null;
		}
		$fields = ['hostId', 'keyId', 'state'];
		if (array_key_exists('server', $value) || $this->operation !== 'confirm')
		{
			if (!$this->isString($value['server'] ?? null))
			{
				return null;
			}
			$uri = new Uri($value['server']);
			if ($uri->getScheme() !== 'https' || $uri->getHost() === '' || $uri->getUserInfo() !== ''
				|| $uri->getQuery() !== '' || $uri->getFragment() !== '')
			{
				return null;
			}
			array_unshift($fields, 'server');
		}
		$result = array_intersect_key($value, array_flip($fields));
		foreach (['apiSecret', 'webhookSecret'] as $key)
		{
			if ($requireSecrets || array_key_exists($key, $value))
			{
				if (!is_string($value[$key] ?? null) || preg_match('/\A[A-Za-z0-9_-]{43}\z/D', $value[$key]) !== 1)
				{
					return null;
				}
				$result[$key] = $value[$key];
			}
		}
		if (array_key_exists('probe', $value))
		{
			$probe = $this->validateProbe($value['probe']);
			if ($probe === null)
			{
				return null;
			}
			$result['probe'] = $probe;
		}
		if (array_key_exists('webhookSignature', $value))
		{
			$status = SignatureStatus::validate($value['webhookSignature']);
			if ($status === null || $status['host_id'] !== $value['hostId'])
			{
				return null;
			}
			$result['webhookSignature'] = $status;
		}

		if ($this->operation === 'confirm' && ($value['state'] !== 'confirmed' || !isset($result['probe'])))
		{
			return null;
		}

		return $result;
	}

	private function validateProbe(mixed $probe): ?array
	{
		if (!is_array($probe) || !is_bool($probe['ok'] ?? null) || !array_key_exists('reason', $probe)
			|| !array_key_exists('status', $probe) || !is_int($probe['durationMs'] ?? null) || $probe['durationMs'] < 0
			|| ($probe['status'] !== null
				&& (!is_int($probe['status']) || $probe['status'] < 100 || $probe['status'] > 599)))
		{
			return null;
		}
		$ok = $probe['ok'];
		$reason = $probe['reason'];
		if ($reason !== null && !in_array($reason, self::PROBE_REASONS, true))
		{
			$ok = false;
			$reason = 'probe_unknown';
		}
		elseif ($ok)
		{
			if ($reason !== null || $probe['status'] === null || $probe['status'] < 200 || $probe['status'] > 299)
			{
				return null;
			}
		}
		elseif ($reason === null
			|| ($reason === 'http_status' && ($probe['status'] === null
				|| ($probe['status'] >= 200 && $probe['status'] <= 299)))
			|| ($reason !== 'http_status' && $probe['status'] !== null))
		{
			return null;
		}

		return ['ok' => $ok, 'reason' => $reason, 'status' => $probe['status'], 'durationMs' => $probe['durationMs']];
	}

	private function errors(mixed $errors): Result
	{
		if (!is_array($errors) || $errors === [])
		{
			return $this->unavailable();
		}
		$result = new Result();
		foreach ($errors as $error)
		{
			if (!is_array($error) || !in_array($error['code'] ?? null, self::ERROR_CODES, true))
			{
				continue;
			}
			$customData = [];
			$data = is_array($error['customData'] ?? null) ? $error['customData'] : [];
			if (is_int($data['revokePending'] ?? null) && $data['revokePending'] >= 0)
			{
				$customData['revokePending'] = $data['revokePending'];
			}
			if (is_int($data['httpStatus'] ?? null) && $data['httpStatus'] >= 100 && $data['httpStatus'] <= 599)
			{
				$customData['httpStatus'] = $data['httpStatus'];
			}
			if (in_array($data['platformCode'] ?? null, self::PLATFORM_CODES, true))
			{
				$customData['platformCode'] = $data['platformCode'];
			}
			if (isset($data['supported']) && is_array($data['supported'])
				&& $data['supported'] === [1])
			{
				$customData['supported'] = [1];
			}
			$result->addError(new Error('The document service refused the operation.', $error['code'], $customData));
		}

		return $result->isSuccess() ? $this->unavailable() : $result;
	}

	private function isString(mixed $value): bool
	{
		return is_string($value) && $value !== '' && strlen($value) <= 2048
			&& preg_match('/[\x00-\x20\x7f]/', $value) !== 1;
	}

	private function unavailable(): Result
	{
		return (new Result())->addError(new Error(
			'The document service is unavailable. Try again later.', 'vibeoffice_documentproxy_unavailable',
		));
	}
}
