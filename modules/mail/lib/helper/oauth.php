<?php

namespace Bitrix\Mail\Helper;

use Bitrix\Main;
use Bitrix\Mail;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Web\Uri;
use Bitrix\Mail\Helper\OAuth\UserData;
use Bitrix\Mail\Helper\Mailbox\OAuthFailureContext;
use Bitrix\Mail\Helper\Mailbox\ProviderAccessRestriction;
use Bitrix\Mail\Internal\Service\OAuth\TokenLock;
use Bitrix\Mail\Internal\Service\Mailbox\Avatar\ProviderRequestDeadline;
use Bitrix\Socialservices\OAuth\StateService;


abstract class OAuth
{

	/**
	 * @var \CSocServOAuthTransport
	 */
	protected $oauthEntity;

	protected $service, $storedUid;

	public const WEB_TYPE = 'web';
	public const MOBILE_TYPE = 'mobile';

	public const ERROR_SCENARIO_ADMIN_CONSENT = 'admin_consent';
	public const ERROR_SCENARIO_BLOCKED_BY_ADMIN = 'blocked_by_admin';
	public const ERROR_SCENARIO_RETRY = 'retry';
	public const ERROR_SCENARIO_CANCELLED = 'cancelled';
	public const ERROR_SCENARIO_GENERIC = 'generic';
	private const UID_PATTERN = '/^[a-f0-9]{1,32}$/';
	private const FAILURE_KIND_RENEWAL_UNAVAILABLE = 'renewal_unavailable';
	private const FAILURE_KIND_PROVIDER_REFUSED = 'provider_refused';
	private const PROVIDER_ERROR_STAGE_SCOPED = 'scoped';
	private const PROVIDER_ERROR_STAGE_LEGACY = 'legacy';
	private const PROVIDER_ERROR_STAGE_NONE = 'none';
	private const MAX_MICROSOFT_ERROR_CODES = 5;
	private const MAX_MICROSOFT_ERROR_CODE = 9999999999;
	protected UserData $publicUserData;
	private $storedTokenRow = null;
	private ?string $storedTokenRowUid = null;
	private ?OAuthFailureContext $lastRefreshFailure = null;

	/**
	 * Returns the list of supported services
	 *
	 * @return array
	 */
	public static function getKnownServices()
	{
		static $knownServices;

		if (is_null($knownServices))
		{
			$knownServices = [
				OAuth\Google::getServiceName(),
				OAuth\LiveId::getServiceName(),
				OAuth\Yandex::getServiceName(),
				OAuth\Mailru::getServiceName(),
				OAuth\Office365::getServiceName(),
			];
		}

		return $knownServices;
	}

	/**
	 * Returns helper instance
	 *
	 * @param string $service Service name.
	 * @return \Bitrix\Mail\Helper\OAuth|false
	 */
	public static function getInstance($service = null): bool|OAuth
	{
		if (get_called_class() != get_class())
		{
			$className = get_called_class();
			$service = $className::getServiceName();
		}
		else
		{
			if (!in_array($service, self::getKnownServices()))
			{
				return false;
			}

			$className = sprintf('%s\OAuth\%s', __NAMESPACE__, $service);
		}

		if (!Main\Loader::includeModule('socialservices'))
		{
			return false;
		}

		$instance = new $className;

		$instance->service = $service;
		$instance->storedUid = sprintf('%x%x', time(), rand(0, 0xffffffff));

		if (!$instance->check())
		{
			return false;
		}

		return $instance;
	}

	/**
	 * Returns helper instance by packed metadata
	 *
	 * @param string $meta Packed metadata.
	 * @return \Bitrix\Mail\Helper\OAuth|false
	 */
	public static function getInstanceByMeta($meta)
	{
		if ($meta = static::parseMeta($meta))
		{
			if ($instance = self::getInstance($meta['service']))
			{
				if ('oauthb' == $meta['type'])
				{
					$instance->storedUid = $meta['key'];
				}

				return $instance;
			}
		}
	}

	/**
	 * Returns packed metadata for instance
	 *
	 * @return string
	 * @throws Main\ObjectException
	 */
	public function buildMeta()
	{
		return sprintf(
			"\x00oauthb\x00%s\x00%s",
			$this->getServiceName(),
			$this->getStoredUid()
		);
	}

	/**
	 * Returns unpacked metadata
	 *
	 * @param string $meta Packed metadata.
	 * @return array
	 */
	public static function parseMeta($meta)
	{
		$regex = sprintf(
			'/^\x00(oauthb)\x00(%s)\x00([a-f0-9]+)$/',
			join(
				'|',
				array_map(
					function ($item)
					{
						return preg_quote($item, '/');
					},
					self::getKnownServices()
				)
			)
		);

		if (!preg_match($regex, $meta, $matches))
		{
			if (!preg_match('/^\x00(oauth)\x00(google|liveid)\x00(\d+)$/', $meta, $matches))
			{
				return null;
			}
		}

		return array(
			'type' => $matches[1],
			'service' => $matches[2],
			'key' => $matches[3],
		);
	}

	/**
	 * Returns token from socialservices
	 *
	 * @param string $service Service name.
	 * @param string $key User ID.
	 * @return string|null
	 */
	private static function getSocservToken($service, $key)
	{
		if (Main\Loader::includeModule('socialservices'))
		{
			switch ($service)
			{
				case 'google':
					$oauthClient = new \CSocServGoogleOAuth($key);
					$oauthClient->getEntityOAuth()->addScope('https://mail.google.com/');
					break;
				case 'liveid':
					$oauthClient = new \CSocServLiveIDOAuth($key);
					$oauthClient->getEntityOAuth()->addScope(['wl.imap', 'wl.offline_access']);
					break;
			}

			if (!empty($oauthClient))
			{
				return $oauthClient->getStorageToken() ?: false;
			}
		}

		return null;
	}

	/**
	 * Returns token by packed metadata
	 *
	 * @param string $meta Packed metadata.
	 * @param int $expireGapSeconds Gap needed for using token, to ensure when we use token it still alive
	 *
	 * @return string|null
	 */
	public static function getTokenByMeta($meta, int $expireGapSeconds = 10)
	{
		if ($meta = static::parseMeta($meta))
		{
			if ('oauthb' == $meta['type'])
			{
				if ($oauthHelper = self::getInstance($meta['service']))
				{
					return $oauthHelper->getStoredToken($meta['key'], $expireGapSeconds) ?: false;
				}
			}
			else if ('oauth' == $meta['type'])
			{
				return self::getSocservToken($meta['service'], $meta['key']);
			}
		}
	}

	/**
	 * Returns user data by packed metadata
	 *
	 * @param string $meta Packed metadata.
	 * @param boolean $secure Strip raw data (includes tokens).
	 * @param int|null $profileTimeout Seconds the profile request may wait for the connection and for each read
	 * of the answer, not for the whole answer; without a deadline the renewal of a token keeps the waits of the
	 * service, and so does null.
	 * @param ProviderRequestDeadline|null $deadline The moment the renewal of the token and the profile have to
	 * end by, for the services that support it; a token of socialservices is then taken only while it is alive,
	 * since its renewal keeps the waits of that module. Null keeps every request as it was.
	 * @return array|null
	 */
	public static function getUserDataByMeta(
		$meta,
		$secure = true,
		?int $profileTimeout = null,
		?ProviderRequestDeadline $deadline = null,
	)
	{
		if ($meta = static::parseMeta($meta))
		{
			if ($oauthHelper = self::getInstance($meta['service']))
			{
				if ($deadline !== null)
				{
					$oauthHelper->limitRequestsBy($deadline);
				}

				if ('oauthb' == $meta['type'])
				{
					$oauthHelper->getStoredToken($meta['key']);
				}
				else if ('oauth' == $meta['type'])
				{
					$token = $deadline !== null
						? self::getAliveSocservToken($meta['service'], $meta['key'])
						: self::getSocservToken($meta['service'], $meta['key'])
					;
					if ($token)
					{
						$oauthHelper->getOAuthEntity()->setToken($token);
					}
				}

				if ($profileTimeout !== null)
				{
					$oauthHelper->limitProfileRequest($profileTimeout);
				}

				return $oauthHelper->getUserData($secure);
			}
		}

		return null;
	}

	/**
	 * Bounds the waits of the next profile requests; a service without the support keeps its own waits.
	 */
	protected function limitProfileRequest(int $seconds): void
	{
	}

	/**
	 * Ends the next requests for tokens and for the profile by the deadline; a service without the support keeps
	 * its own waits.
	 */
	protected function limitRequestsBy(ProviderRequestDeadline $deadline): void
	{
	}

	/**
	 * The token socialservices keeps for the user while it is alive, never renewed here: the renewal of
	 * socialservices waits by the limits of that module, which a deadline cannot shorten.
	 *
	 * @param string $service Service name.
	 * @param string $key User ID.
	 * @return string|null
	 */
	private static function getAliveSocservToken($service, $key): ?string
	{
		if ((int)$key <= 0 || !Main\Loader::includeModule('socialservices'))
		{
			return null;
		}
		$externalAuthId = match ($service)
		{
			'google' => \CSocServGoogleOAuth::ID,
			'liveid' => \CSocServLiveIDOAuth::ID,
			default => null,
		};
		if ($externalAuthId === null)
		{
			return null;
		}

		$row = \Bitrix\Socialservices\UserTable::getList([
			'select' => ['OATOKEN', 'OATOKEN_EXPIRES'],
			'filter' => [
				'=USER_ID' => (int)$key,
				'=EXTERNAL_AUTH_ID' => $externalAuthId,
			],
			'limit' => 1,
		])->fetch();
		if (!is_array($row) || empty($row['OATOKEN']))
		{
			return null;
		}
		$expires = (int)$row['OATOKEN_EXPIRES'];

		return $expires > 0 && $expires < time() ? null : (string)$row['OATOKEN'];
	}

	/**
	 * Returns service interface entity
	 *
	 * @return mixed
	 */
	public function getOAuthEntity()
	{
		return $this->oauthEntity;
	}

	/**
	 * Returns instance UID
	 *
	 * @return string
	 */
	public function getStoredUid()
	{
		return $this->storedUid;
	}

	/**
	 * Returns server OAuth handler URI
	 *
	 * @param boolean $final Skip Bitrix24 proxy.
	 * @return string
	 */
	public function getRedirect(bool $final = true): string
	{
		if (isModuleInstalled('bitrix24') && defined('BX24_HOST_NAME') && !$final)
		{
			return $this->getControllerUrl() . '/redirect.php';
		}
		else
		{
			$uri = new Uri(Main\Engine\UrlManager::getInstance()->getHostUrl().'/bitrix/tools/mail_oauth.php');
			return $uri->getLocator();
		}
	}

	/**
	 * Returns service OAuth endpoint URI
	 *
	 * @return string
	 */
	public function getUrl(): string
	{
		$stateFields = [
			'check_key' => \CSocServAuthManager::getUniqueKey(),
			'service' => $this->service,
			'uid' => $this->storedUid,
		];
		$stateToken = StateService::getInstance()->createState($stateFields);

		if (isModuleInstalled('bitrix24') && defined('BX24_HOST_NAME'))
		{
			$portalRedirectUri = new Uri($this->getRedirect());
			$portalRedirectUri->addParams([
				'state' => $stateToken,
			]);
			$state = (string)$portalRedirectUri;
		}
		else
		{
			$state = $stateToken;
		}

		$redirect = $this->getRedirect(false);

		if ($this->oauthEntity instanceof \CMailRu2Interface)
		{
			return $this->oauthEntity->getAuthUrl($redirect, $state, true);
		}

		return $this->oauthEntity->getAuthUrl($redirect, $state);
	}

	/**
	 * Fetches token by instance UID from DB
	 *
	 * The cached row belongs to the UID it was read for: another UID or a forced reload reads the
	 * table again.
	 *
	 * @param bool $forceReload Skip the cached row.
	 * @return array|false
	 */
	protected function fetchStoredToken(bool $forceReload = false): bool|array
	{
		if ($forceReload || $this->storedTokenRowUid !== (string)$this->storedUid)
		{
			$this->storedTokenRow = null;
			$this->storedTokenRowUid = null;
		}

		if (!is_null($this->storedTokenRow))
		{
			return $this->storedTokenRow;
		}

		$this->storedTokenRow = Mail\Internals\OAuthTable::getList([
			'select' => [
				'ID',
				'UID',
				'TOKEN',
				'REFRESH_TOKEN',
				'TOKEN_EXPIRES',
			],
			'filter' => [
				'=UID' => $this->storedUid,
			],
			'order' => [
				'ID' => 'DESC',
			],
		])->fetch();

		if ($this->storedTokenRow === false)
		{
			$this->storedTokenRow = null;

			return false;
		}
		$this->storedTokenRowUid = (string)$this->storedUid;

		return $this->storedTokenRow;
	}

	/**
	 * Whether refresh and callback of the service take the token lock of the UID.
	 *
	 * @return bool
	 */
	protected function requiresTokenLock(): bool
	{
		return false;
	}

	protected function createTokenLock(): TokenLock
	{
		return new TokenLock();
	}

	/**
	 * How long a refresh or callback waits for the token lock held by another process.
	 *
	 * The holder keeps the lock through its exchange with the token endpoint of the provider and
	 * the write of the row, and through nothing else: the callback reads the profile once the
	 * lock is released. So a service that takes the lock answers with a wait no shorter than the
	 * worst case of that exchange: a wait cut before the holder is done turns a slow provider
	 * into a refusal. The wait occupies a worker and a database connection, so it is bounded by
	 * TokenLock::MAX_TIMEOUT_SECONDS.
	 *
	 * @return int Seconds.
	 */
	protected function getTokenLockTimeoutSeconds(): int
	{
		return TokenLock::DEFAULT_TIMEOUT_SECONDS;
	}

	/**
	 * Takes the token lock of the current UID, null when it is not held: timed out, failed or not
	 * supported by the database.
	 */
	private function acquireTokenLock(int $oauthId): ?TokenLock
	{
		try
		{
			$lock = $this->createTokenLock();
			if ($lock->acquire((string)$this->storedUid, $this->getTokenLockTimeoutSeconds()))
			{
				return $lock;
			}
			$resultCode = (string)($lock->getLastResultCode() ?? TokenLock::RESULT_ERROR);
		}
		catch (\Throwable)
		{
			$resultCode = TokenLock::RESULT_ERROR;
		}

		$this->logTokenLockFailure($oauthId, $resultCode);

		return null;
	}

	private function releaseTokenLock(TokenLock $lock, int $oauthId): void
	{
		$lock->release();

		if ($lock->getLastResultCode() === TokenLock::RESULT_RELEASE_FAILED)
		{
			$this->logTokenLockFailure($oauthId, TokenLock::RESULT_RELEASE_FAILED);
		}
	}

	/**
	 * Without the lock nothing is asked and nothing is written: the entity gets the row as the
	 * master has it, and of the access token only one whose lifetime is not over.
	 */
	private function restoreStoredTokensFromMaster(): void
	{
		$pool = Main\Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			$storedTokenRow = $this->fetchStoredToken(true);
		}
		catch (\Throwable)
		{
			$storedTokenRow = false;
		}
		finally
		{
			$pool->useMasterOnly(false);
		}

		$this->restoreStoredTokens($storedTokenRow);
	}

	private function logTokenLockFailure(int $oauthId, string $resultCode): void
	{
		(new Main\Diag\LoggerFactory())->createById('mail.OAuth')?->error(
			'OAuth token lock failed. failureKind={failureKind}, oauthId={oauthId}',
			[
				'failureKind' => 'token_lock_' . $resultCode,
				'oauthId' => $oauthId,
			],
		);
	}

	/**
	 * The rows describe the same state of the token: the same row with the same tokens and expiry.
	 */
	private static function isSameTokenSnapshot(array|bool|null $snapshot, array|bool|null $storedTokenRow): bool
	{
		if (empty($snapshot) || empty($storedTokenRow))
		{
			return empty($snapshot) && empty($storedTokenRow);
		}

		foreach (['ID', 'UID', 'TOKEN', 'REFRESH_TOKEN', 'TOKEN_EXPIRES'] as $field)
		{
			if ((string)($snapshot[$field] ?? '') !== (string)($storedTokenRow[$field] ?? ''))
			{
				return false;
			}
		}

		return true;
	}

	protected function setStoredToken(array $row, int $id): bool
	{
		try
		{
			$result = Mail\Internals\OAuthTable::update($id, $row);
			$saved = $result->isSuccess();
		}
		catch (\Throwable)
		{
			$saved = false;
		}

		if (!$saved)
		{
			$this->logStorageFailure($id);

			return false;
		}

		$this->storedTokenRow = array_merge((array)$this->storedTokenRow, $row, [
			'ID' => $id,
			'UID' => $this->storedUid,
		]);
		$this->storedTokenRowUid = (string)$this->storedUid;
		$this->setOAuthEntityTokens($this->storedTokenRow);

		return true;
	}

	private function restoreStoredTokens(array|bool|null $storedTokenRow): void
	{
		$this->oauthEntity->setToken(self::tokenStillAlive($storedTokenRow));
		$this->oauthEntity->setRefreshToken($storedTokenRow['REFRESH_TOKEN'] ?? '');
		$this->oauthEntity->setAccessTokenExpires((int)($storedTokenRow['TOKEN_EXPIRES'] ?? 0));
	}

	private function logStorageFailure(int $oauthId): void
	{
		(new Main\Diag\LoggerFactory())->createById('mail.OAuth')?->error(
			'OAuth token persistence failed. failureKind={failureKind}, oauthId={oauthId}',
			[
				'failureKind' => 'storage_write_failed',
				'oauthId' => $oauthId,
			],
		);
	}

	public function getLastRefreshFailure(): ?OAuthFailureContext
	{
		return $this->lastRefreshFailure;
	}

	/** Normalizes token endpoint evidence without retaining provider text or transport messages. */
	public static function createRefreshFailure(
		string $provider,
		array $response,
		?Main\Web\HttpClient $client = null,
		bool $transportFailure = false,
	): OAuthFailureContext
	{
		$allowedErrors = [
			'admin_consent_required', 'invalid_grant', 'interaction_required', 'login_required',
			'temporarily_unavailable', 'server_error', 'invalid_client', 'invalid_scope', 'access_denied',
		];
		$error = $response['error'] ?? null;
		$error = is_string($error) && in_array($error, $allowedErrors, true) ? $error : null;
		$microsoftCode = null;
		if ($provider === 'office365' && is_array($response['error_codes'] ?? null))
		{
			foreach ($response['error_codes'] as $code)
			{
				if (
					(is_int($code) || is_string($code))
					&& preg_match('/^[0-9]{1,10}$/D', (string)$code) === 1
					&& in_array((int)$code, [90094, 900941, 7000112, 65001, 50173], true)
				)
				{
					$microsoftCode = (int)$code;
					break;
				}
			}
		}
		$status = $client?->getStatus();
		$transportFailure = $transportFailure || ($client !== null && $client->getError() !== []);

		return new OAuthFailureContext(
			$provider, 'refresh', $transportFailure, $status > 0 ? $status : null,
			$transportFailure ? null : $error, $transportFailure ? null : $microsoftCode,
			true, true, true, false,
		);
	}

	public function renewTokens(): bool
	{
		$this->lastRefreshFailure = null;
		if (!$this->requiresTokenLock())
		{
			return $this->renewStoredTokens($this->fetchStoredToken());
		}

		$snapshot = $this->fetchStoredToken();
		$oauthId = (int)($snapshot['ID'] ?? 0);
		$lock = $this->acquireTokenLock($oauthId);
		if ($lock === null)
		{
			$this->restoreStoredTokensFromMaster();

			return false;
		}

		try
		{
			// The lock keeps the pool on the master, so the row is read as it was saved by
			// whoever held the lock before.
			$storedTokenRow = $this->fetchStoredToken(true);

			if (
				!self::isSameTokenSnapshot($snapshot, $storedTokenRow)
				&& self::tokenStillAlive($storedTokenRow) !== null
			)
			{
				// Another process renewed the token while this one waited: its result is the
				// answer, and the provider is not asked twice.
				$this->setOAuthEntityTokens($storedTokenRow);

				return true;
			}

			return $this->renewStoredTokens($storedTokenRow);
		}
		finally
		{
			$this->releaseTokenLock($lock, $oauthId);
		}
	}

	private function createUnavailableRefreshFailure(bool $refreshPresent): OAuthFailureContext
	{
		$provider = ProviderAccessRestriction::resolveProviderName(static::getServiceName())
			?? static::getServiceName();

		return new OAuthFailureContext(
			$provider, 'refresh', false, null, null, null, true, $refreshPresent,
			$provider !== 'yandex' && method_exists($this->oauthEntity, 'getNewAccessToken'),
			ProviderAccessRestriction::isRestricted($provider) && ProviderAccessRestriction::isFeatureEnabled(),
		);
	}

	private function renewStoredTokens(array|bool|null $storedTokenRow): bool
	{
		if (empty($storedTokenRow) || empty($storedTokenRow['REFRESH_TOKEN']))
		{
			// A renewal that cannot even start leaves in the entity only a token whose lifetime is
			// not over: an expired one handed out afterwards would look alive to IMAP and SMTP,
			// while a live one is still the token of the mailbox.
			$this->oauthEntity->setToken(self::tokenStillAlive($storedTokenRow));
			if (self::tokenStillAlive($storedTokenRow) === null)
			{
				$this->lastRefreshFailure = $this->createUnavailableRefreshFailure(false);
			}
			// Nothing was asked of the provider here, so it named no code.
			$this->logRenewFailure((int)($storedTokenRow['ID'] ?? 0), self::FAILURE_KIND_RENEWAL_UNAVAILABLE);

			return false;
		}

		$this->setOAuthEntityTokens($storedTokenRow);
		$this->oauthEntity->setToken(null);

		if (!$this->oauthEntity->getNewAccessToken($storedTokenRow['REFRESH_TOKEN']))
		{
			if (method_exists($this->oauthEntity, 'getLastRefreshFailure'))
			{
				$this->lastRefreshFailure = $this->oauthEntity->getLastRefreshFailure();
			}
			$this->lastRefreshFailure ??= $this->createUnavailableRefreshFailure(true);
			$this->oauthEntity->setToken(self::tokenStillAlive($storedTokenRow));
			$this->logRenewFailure(
				(int)$storedTokenRow['ID'],
				self::FAILURE_KIND_PROVIDER_REFUSED,
				$this->getProviderRefreshErrorCode(),
				$this->getProviderRefreshMicrosoftErrorCodes(),
				$this->getProviderRefreshErrorStage(),
			);

			return false;
		}

		$tokenData = $this->oauthEntity->getTokenData();

		$row = [
			'TOKEN' => $tokenData['access_token'],
			'TOKEN_EXPIRES' => $tokenData['expires_in'],
		];

		if (!empty($tokenData['refresh_token']))
		{
			$row['REFRESH_TOKEN'] = $tokenData['refresh_token'];
		}

		if (!$this->setStoredToken($row, (int)$storedTokenRow['ID']))
		{
			$this->restoreStoredTokens($storedTokenRow);

			return false;
		}

		return true;
	}

	/**
	 * @param array<int, int> $microsoftErrorCodes
	 */
	private function logRenewFailure(
		int $oauthId,
		string $failureKind,
		string $providerErrorCode = '',
		array $microsoftErrorCodes = [],
		string $providerErrorStage = self::PROVIDER_ERROR_STAGE_NONE,
	): void
	{
		(new Main\Diag\LoggerFactory())->createById('mail.OAuth')?->error(
			// The formatter substitutes the context into the placeholders of the template only,
			// so a template without them reaches the journal carrying nothing.
			'OAuth token renewal failed. failureKind={failureKind}, providerErrorCode={providerErrorCode},'
			. ' microsoftErrorCodes={microsoftErrorCodes}, providerErrorStage={providerErrorStage},'
			. ' oauthId={oauthId}',
			self::buildRenewFailureLogContext(
				$failureKind,
				$providerErrorCode,
				$microsoftErrorCodes,
				$providerErrorStage,
				$oauthId,
			),
		);
	}

	/**
	 * The stored token while its lifetime is not over, null otherwise: a refused renewal hands out
	 * no expired token and takes away no live one.
	 *
	 * TOKEN_EXPIRES is a unix time, and zero there means the lifetime is unknown - not something
	 * to hand out on a refusal.
	 *
	 * @param array|bool|null $storedTokenRow Row of the token storage.
	 * @return string|null
	 */
	private static function tokenStillAlive(array|bool|null $storedTokenRow): ?string
	{
		$row = (array)$storedTokenRow;

		return !empty($row['TOKEN']) && (int)($row['TOKEN_EXPIRES'] ?? 0) > time()
			? (string)$row['TOKEN']
			: null;
	}

	/**
	 * Payload of the renewal failure record: the kind of the failure, the codes of the provider,
	 * the step they come from and the OAuth row.
	 *
	 * Neither the token nor the refresh token belongs here, nor the description of the provider,
	 * which can quote them - a journal is read by more people than a mailbox has. Every value is
	 * bounded here once more, whatever the service layer handed over.
	 *
	 * @param string $failureKind One of the FAILURE_KIND_* constants.
	 * @param string $providerErrorCode Provider error code.
	 * @param array $microsoftErrorCodes Numeric codes of Microsoft.
	 * @param string $providerErrorStage One of the PROVIDER_ERROR_STAGE_* constants.
	 * @param int $oauthId OAuth row ID, zero when the row was not found.
	 * @return array{
	 *     failureKind: string,
	 *     providerErrorCode: string,
	 *     microsoftErrorCodes: array<int, int>,
	 *     providerErrorStage: string,
	 *     oauthId: int
	 * }
	 */
	private static function buildRenewFailureLogContext(
		string $failureKind,
		string $providerErrorCode,
		array $microsoftErrorCodes,
		string $providerErrorStage,
		int $oauthId,
	): array
	{
		$codes = [];
		foreach ($microsoftErrorCodes as $code)
		{
			if (is_int($code) && $code > 0 && $code <= self::MAX_MICROSOFT_ERROR_CODE)
			{
				$codes[$code] = $code;
			}
		}

		$stages = [
			self::PROVIDER_ERROR_STAGE_SCOPED,
			self::PROVIDER_ERROR_STAGE_LEGACY,
			self::PROVIDER_ERROR_STAGE_NONE,
		];

		return [
			'failureKind' => self::sanitizeProviderErrorCode($failureKind),
			'providerErrorCode' => self::sanitizeProviderErrorCode($providerErrorCode),
			'microsoftErrorCodes' => array_slice(array_values($codes), 0, self::MAX_MICROSOFT_ERROR_CODES),
			'providerErrorStage' => in_array($providerErrorStage, $stages, true)
				? $providerErrorStage
				: self::PROVIDER_ERROR_STAGE_NONE,
			'oauthId' => $oauthId,
		];
	}

	/**
	 * The provider error code is known only to the service specific layer; a service that does
	 * not report one leaves the refusal unexplained, which is still a refusal.
	 *
	 * @return string
	 */
	protected function getProviderRefreshErrorCode(): string
	{
		return '';
	}

	/**
	 * Numeric codes of Microsoft of the refused renewal; other services name none.
	 *
	 * @return array<int, int>
	 */
	protected function getProviderRefreshMicrosoftErrorCodes(): array
	{
		return [];
	}

	/**
	 * The step of the renewal the provider codes come from.
	 *
	 * @return string One of the PROVIDER_ERROR_STAGE_* constants.
	 */
	protected function getProviderRefreshErrorStage(): string
	{
		return self::PROVIDER_ERROR_STAGE_NONE;
	}

	/**
	 * Sets token, refresh token and token expiration for the OAuth entity.
	 *
	 * @param array{
	 *     TOKEN: string|null,
	 *     REFRESH_TOKEN: string,
	 *     TOKEN_EXPIRES?: int
	 * } $tokenData Array with token data.
	 * @return void
	 */
	private function setOAuthEntityTokens(array $tokenData): void
	{
		$this->oauthEntity->setToken($tokenData['TOKEN']);
		$this->oauthEntity->setRefreshToken($tokenData['REFRESH_TOKEN']);
		$this->oauthEntity->setAccessTokenExpires((int)($tokenData['TOKEN_EXPIRES'] ?? 0));
	}

	/**
	 * Returns token by instance UID
	 *
	 * @param string $uid Instance UID.
	 * @param int $expireGapSeconds Gap needed for using token, to ensure when we use token it still alive
	 *
	 * @return string|null
	 */
	public function getStoredToken($uid = null, int $expireGapSeconds = 10)
	{
		$this->lastRefreshFailure = null;
		$token = null;

		if (!empty($uid))
		{
			$this->storedUid = $uid;
		}

		$item = $this->fetchStoredToken();

		if (!empty($item))
		{
			$this->setOAuthEntityTokens($item);

			$expireThreshold = time() + $expireGapSeconds;

			$token = $item['TOKEN'];

			if (empty($token) || $item['TOKEN_EXPIRES'] > 0 && $item['TOKEN_EXPIRES'] < $expireThreshold)
			{
				// The branch is entered by the freshness gap, not by the expiry itself, so a refused
				// renewal still hands out the stored token while its lifetime is not over - and
				// nothing once it is.
				// A refused renewal may have read the row again, so the fallback is the row as
				// it is stored now.
				$token = $this->renewTokens()
					? $this->oauthEntity->getToken()
					: self::tokenStillAlive($this->fetchStoredToken());
			}
		}

		return $token;
	}

	/**
	 * Obtains tokens from service
	 *
	 * @param string $code Service authorization code.
	 * @return boolean
	 */
	public function getAccessToken($code = null)
	{
		if ($code)
		{
			$this->oauthEntity->setCode($code);
		}

		$oauthData = $_SESSION['OAUTH_DATA'];

		$result = $this->oauthEntity->getAccessToken($this->getRedirect(false));

		$_SESSION['OAUTH_DATA'] = $oauthData;

		return $result;
	}

	/**
	 * Returns user data
	 *
	 * @param boolean $secure Strip raw data (includes tokens).
	 * @return array|null
	 */
	public function getUserData($secure = true)
	{
		try
		{
			$userData = $this->oauthEntity->getCurrentUser();
		}
		catch (Main\SystemException $e)
		{
		}

		if (!empty($userData))
		{
			return array_merge(
				$this->mapUserData($userData),
				$secure ? array() : array('__data' => $userData)
			);
		}
	}

	/**
	 * Returns unified user data
	 *
	 * @param array $userData User data.
	 * @return array
	 */
	abstract protected function mapUserData(array $userData);

	/**
	 * Returns service name
	 *
	 * @throws \Bitrix\Main\ObjectException
	 * @return string
	 */
	public static function getServiceName()
	{
		throw new Main\ObjectException('abstract');
	}

	/**
	 * Convert expires to unixtime, because it can be interval like 3600 seconds or date
	 *
	 * @param int $intervalOrTime Unixtime or seconds to expire
	 *
	 * @return int
	 */
	public static function convertTokenExpiresToUnixtimeIfNeed(int $intervalOrTime): int
	{
		$year = 60 * 60 * 24 * 365;
		$maxExpectedLifetime = 5 * $year;
		$isInterval = $intervalOrTime <= $maxExpectedLifetime;

		return $isInterval ? $intervalOrTime + time() : $intervalOrTime;
	}

	public function saveResponse($state): bool
	{
		unset($this->publicUserData);
		if ($this->requiresTokenLock())
		{
			return $this->saveResponseUnderLock((array)$state);
		}

		if ($this->storedUid !== $state['uid'])
		{
			$this->storedTokenRow = null;
		}
		$this->storedUid = $state['uid'];
		$item = $this->fetchStoredToken();
		$this->restoreStoredTokens($item);

		if (!empty($_REQUEST['code']) && \CSocServAuthManager::checkUniqueKey())
		{
			return $this->exchangeCodeAndStore((string)$_REQUEST['code'], $item);
		}

		$this->restoreStoredTokens($item);

		return false;
	}

	/**
	 * The callback of a service that serializes its tokens: the state must name this service and
	 * a UID of the stored format, and the code is exchanged and stored only under the lock of the
	 * UID - against the row as it is stored then, so a concurrent refresh cannot outlive it.
	 *
	 * Under the lock only what the stored pair comes from: the exchange with the token endpoint
	 * and the write of the row. The profile of the user is read once the lock is released, so the
	 * hold is bounded by the token endpoint alone, which is what the wait of a competitor
	 * (getTokenLockTimeoutSeconds()) is derived from. The profile is still published only after
	 * the tokens are stored, and a refused exchange stores and publishes nothing.
	 *
	 * The state, with the check key of the session, stays what binds the callback to the user who
	 * started the authorization.
	 */
	private function saveResponseUnderLock(array $state): bool
	{
		$uid = $state['uid'] ?? null;
		if (
			!is_string($uid)
			|| !preg_match(self::UID_PATTERN, $uid)
			|| ($state['service'] ?? null) !== static::getServiceName()
		)
		{
			return false;
		}

		$this->storedUid = $uid;

		if (empty($_REQUEST['code']) || !\CSocServAuthManager::checkUniqueKey())
		{
			$this->restoreStoredTokens($this->fetchStoredToken());

			return false;
		}

		$snapshot = $this->fetchStoredToken();
		$oauthId = (int)($snapshot['ID'] ?? 0);
		$lock = $this->acquireTokenLock($oauthId);
		if ($lock === null)
		{
			$this->restoreStoredTokensFromMaster();

			return false;
		}

		try
		{
			$item = $this->fetchStoredToken(true);
			$this->restoreStoredTokens($item);

			// The entity already holds the stored tokens, so a refused exchange must not go on
			// with the old pair as the new one.
			if (!$this->getAccessToken((string)$_REQUEST['code']) || !$this->storeExchangedTokens($item))
			{
				$this->restoreStoredTokens($item);

				return false;
			}
		}
		finally
		{
			$this->releaseTokenLock($lock, $oauthId);
		}

		return $this->publishStoredUserData();
	}

	/**
	 * Stores the tokens the entity got for the code, as the row of the current UID.
	 *
	 * @param array|bool|null $item The row as it was stored before the exchange.
	 * @return bool
	 */
	private function storeExchangedTokens(array|bool|null $item): bool
	{
		$tokenData = (array)$this->oauthEntity->getTokenData();

		return $this->storeTokenFields(
			[
				'UID' => $this->getStoredUid(),
				'TOKEN' => $tokenData['access_token'] ?? null,
				'REFRESH_TOKEN' => $tokenData['refresh_token'] ?? '',
				'TOKEN_EXPIRES' => $tokenData['expires_in'] ?? 0,
			],
			$item,
		);
	}

	/**
	 * Reads and publishes the profile of the user whose tokens are stored, outside of the lock.
	 *
	 * The row stays what the mailbox runs on even when the profile cannot be read: then nothing
	 * is published and the callback fails, as the mailbox is not connected without the address.
	 *
	 * @return bool
	 */
	private function publishStoredUserData(): bool
	{
		$userData = $this->getUserData(false);
		if (empty($userData))
		{
			return false;
		}

		$this->publishUserData($userData);

		return true;
	}

	private function exchangeCodeAndStore(string $code, array|bool|null $item): bool
	{
		// The entity already holds the stored tokens, so a refused exchange must not go on to
		// read the user with the old access token and store the old pair as the new one.
		if (!$this->getAccessToken($code))
		{
			$this->restoreStoredTokens($item);

			return false;
		}

		if ($userData = $this->getUserData(false))
		{
			$fields = [
				'UID' => $this->getStoredUid(),
				'TOKEN' => $userData['__data']['access_token'],
				'REFRESH_TOKEN' => $userData['__data']['refresh_token'],
				'TOKEN_EXPIRES' => $userData['__data']['expires_in'],
			];

			if (!$this->storeTokenFields($fields, $item))
			{
				$this->restoreStoredTokens($item);

				return false;
			}

			$this->publishUserData($userData);

			return true;
		}

		$this->restoreStoredTokens($item);

		return false;
	}

	/**
	 * Adds the row of the UID or updates the stored one; the entity is left with what was stored.
	 *
	 * @param array $fields Fields of the row.
	 * @param array|bool|null $item The stored row, empty when there is none.
	 * @return bool
	 */
	private function storeTokenFields(array $fields, array|bool|null $item): bool
	{
		if (!empty($item))
		{
			return $this->setStoredToken($fields, (int)$item['ID']);
		}

		try
		{
			$result = Mail\Internals\OAuthTable::add($fields);
			$saved = $result->isSuccess();
		}
		catch (\Throwable)
		{
			$saved = false;
		}

		if (!$saved)
		{
			$this->logStorageFailure(0);

			return false;
		}
		$this->storedTokenRow = array_merge($fields, ['ID' => (int)$result->getId()]);
		$this->storedTokenRowUid = (string)$this->storedUid;
		$this->setOAuthEntityTokens($this->storedTokenRow);

		return true;
	}

	/**
	 * @param array $userData Mapped user data with the raw data of the provider under `__data`.
	 */
	private function publishUserData(array $userData): void
	{
		$this->setPublicUserData($this->buildPublicUserData($userData));
	}

	protected function buildPublicUserData(array $userData): UserData
	{
		$userDataObject = new UserData(
			(string) $userData['email'],
			(string) $userData['first_name'],
			(string) $userData['last_name'],
			(string) $userData['full_name'],
			(string) ($userData['image'] ?? '')
		);

		if (isset($userData['__data']['emailIsIntended']))
		{
			$userDataObject->setEmailIsIntended((bool)$userData['__data']['emailIsIntended']);
		}
		else
		{
			$userDataObject->setEmailIsIntended(false);
		}

		if (isset($userData['__data']['userPrincipalName']))
		{
			$userDataObject->setUserPrincipalName((string)$userData['__data']['userPrincipalName']);
		}

		if (($userData[Mail\Helper\OAuth\Yandex::IMAGE_IS_STUB] ?? false) === true)
		{
			$userDataObject->setImageIsStub(true);
		}

		return $userDataObject;
	}

	protected function setPublicUserData(UserData $userData): void
	{
		$this->publicUserData = $userData;
	}

	public function getPublicUserData(): UserData
	{
		return $this->publicUserData;
	}

	/**
	 * Maps a provider error response to one of the ERROR_SCENARIO_* cases.
	 *
	 * A provider specific code found in the description wins over the top-level error code:
	 * Microsoft keeps the latter generic and names the cause only in the description. Unknown
	 * input falls back to the generic scenario: an unexplained failure is still a failure the
	 * user has to be told about.
	 *
	 * @param string $errorCode Provider `error` parameter.
	 * @param string $errorDescription Provider `error_description` parameter, used only to look up a provider code.
	 * @return string One of the ERROR_SCENARIO_* constants.
	 */
	public static function classifyProviderError(string $errorCode, string $errorDescription = ''): string
	{
		// Scenarios whose text names Microsoft are reachable only by codes Microsoft alone
		// sends: `admin_consent_required` and the AADSTS numbers below. The rest of the map is
		// standard (RFC 6749, OpenID Connect), so any of the five providers with external
		// authorization can send it - and for them `unauthorized_client` usually means our own
		// application is misconfigured, not that a tenant administrator blocked access. Such a
		// refusal therefore goes to the generic scenario, whose text names no provider.
		// Microsoft names the real cause in the description and keeps the top-level code generic:
		// an application awaiting administrator approval comes back as
		// `access_denied` + `AADSTS90094: The grant requires admin permission`. Therefore a
		// recognized provider code is resolved FIRST - read the other way round, the most common
		// refusal of this task would pass for a user closing the window: silently, with no hint
		// and no counter. Codes we do not know (`AADSTS65004` - the user really did decline)
		// leave the decision to the top-level code below.
		$scenarioByProviderCode = [
			'65001' => self::ERROR_SCENARIO_ADMIN_CONSENT,
			'90094' => self::ERROR_SCENARIO_ADMIN_CONSENT,
			'900941' => self::ERROR_SCENARIO_ADMIN_CONSENT,
			'7000112' => self::ERROR_SCENARIO_BLOCKED_BY_ADMIN,
		];

		if (preg_match('/AADSTS(\d+)/i', $errorDescription, $matches)
			&& isset($scenarioByProviderCode[$matches[1]]))
		{
			return $scenarioByProviderCode[$matches[1]];
		}

		// Scenarios whose text names Microsoft are reachable only by codes Microsoft alone
		// sends: `admin_consent_required` and the AADSTS numbers above. The rest of the map is
		// standard (RFC 6749, OpenID Connect), so any of the five providers with external
		// authorization can send it - and for them `unauthorized_client` usually means our own
		// application is misconfigured, not that a tenant administrator blocked access. Such a
		// refusal therefore goes to the generic scenario, whose text names no provider.
		$scenarioByCode = [
			'access_denied' => self::ERROR_SCENARIO_CANCELLED,
			'admin_consent_required' => self::ERROR_SCENARIO_ADMIN_CONSENT,
			'invalid_grant' => self::ERROR_SCENARIO_RETRY,
			'interaction_required' => self::ERROR_SCENARIO_RETRY,
			'login_required' => self::ERROR_SCENARIO_RETRY,
		];

		$code = mb_strtolower(trim($errorCode));

		return $scenarioByCode[$code] ?? self::ERROR_SCENARIO_GENERIC;
	}

	/**
	 * Returns the message shown for a scenario, or null when the scenario is silent.
	 *
	 * Provider wording never reaches the user: the text comes from our language files only.
	 *
	 * @param string $scenario One of the ERROR_SCENARIO_* constants.
	 * @return array{title: string, text: string}|null
	 */
	public static function getErrorScenarioMessage(string $scenario): ?array
	{
		if ($scenario === self::ERROR_SCENARIO_CANCELLED)
		{
			return null;
		}

		// Phrase keys are spelled out, not built from the scenario id: a composed key is
		// invisible both to a developer searching the code and to the phrase linter.
		$phraseKeys = [
			self::ERROR_SCENARIO_ADMIN_CONSENT => [
				'MAIL_OAUTH_ERROR_ADMIN_CONSENT_TITLE',
				'MAIL_OAUTH_ERROR_ADMIN_CONSENT_TEXT',
			],
			self::ERROR_SCENARIO_BLOCKED_BY_ADMIN => [
				'MAIL_OAUTH_ERROR_BLOCKED_BY_ADMIN_TITLE',
				'MAIL_OAUTH_ERROR_BLOCKED_BY_ADMIN_TEXT',
			],
			self::ERROR_SCENARIO_RETRY => [
				'MAIL_OAUTH_ERROR_RETRY_TITLE',
				'MAIL_OAUTH_ERROR_RETRY_TEXT',
			],
			self::ERROR_SCENARIO_GENERIC => [
				'MAIL_OAUTH_ERROR_GENERIC_TITLE',
				'MAIL_OAUTH_ERROR_GENERIC_TEXT',
			],
		];

		[$titleKey, $textKey] = $phraseKeys[$scenario] ?? $phraseKeys[self::ERROR_SCENARIO_GENERIC];

		return [
			'title' => (string)Loc::getMessage($titleKey),
			'text' => (string)Loc::getMessage($textKey),
		];
	}

	/**
	 * Reduces a provider error code to an identifier before it is shown or handed out.
	 *
	 * The value comes from the request, so without this it could carry arbitrary text into
	 * the portal interface under the guise of an error code.
	 *
	 * @param string $errorCode Provider `error` parameter.
	 * @return string
	 */
	public static function sanitizeProviderErrorCode(string $errorCode): string
	{
		return mb_substr(preg_replace('/[^A-Za-z0-9_.-]/', '', $errorCode), 0, 64);
	}

	/**
	 * Reports a failed authorization to the opener and closes the window.
	 *
	 * Nothing is shown here: the window is a transport, and the reason belongs to the
	 * connect form, which shows it as a hint next to the button. Cancelled attempts report
	 * nothing at all: the form unblocks itself on the closed window.
	 *
	 * @param array $state Response data.
	 * @param string $errorCode Provider `error` parameter.
	 * @param string $errorDescription Provider `error_description` parameter.
	 * @return void
	 */
	public function renderError(array $state, string $errorCode, string $errorDescription = ''): void
	{
		$this->storedUid = (string)($state['uid'] ?? '');

		$scenario = self::classifyProviderError($errorCode, $errorDescription);
		$message = self::getErrorScenarioMessage($scenario);

		// The code is shown to the user and handed to the client, so it is reduced to an
		// identifier first: a provider code looks like `admin_consent_required` or
		// `AADSTS65001`, and anything else would be arbitrary text displayed as ours.
		$errorCode = self::sanitizeProviderErrorCode($errorCode);

		if ($message !== null && $errorCode !== '')
		{
			// The hint renders the text as markup (ui.tour sets innerHTML), so the provider
			// code: the only value here that comes from outside - is escaped as html.
			$message['text'] .= '<br>' . Loc::getMessage(
				'MAIL_OAUTH_ERROR_CODE',
				['#CODE#' => htmlspecialcharsbx($errorCode)]
			);
		}
		?>

		<script>

			(function() {

				var targetWindow = window.opener;

				<?php if ($message !== null): ?>
					if (targetWindow && targetWindow.BX && targetWindow.BX.onCustomEvent)
					{
						targetWindow.BX.onCustomEvent(
							'OnMailOAuthBError',
							[
								'<?=\CUtil::jsEscape($this->getStoredUid()) ?>',
								'<?=\CUtil::jsEscape($scenario) ?>',
								'<?=\CUtil::jsEscape($message['title']) ?>',
								'<?=\CUtil::jsEscape($message['text']) ?>',
								'<?=\CUtil::jsEscape($errorCode) ?>'
							]
						);
					}
				<?php endif; ?>

				// Let the opener handle the event before the window goes away.
				setTimeout(function() { window.close(); }, 100);

			})();

		</script>

		<?php
	}

	/**
	 * Handles service response
	 *
	 * @param array $state Response data.
	 * @return void
	 */
	public function handleResponse(array $state, $context = self::WEB_TYPE): void
	{
        if ($this->saveResponse($state))
        {
			if ($context === self::WEB_TYPE)
			{
				?>

				<script>

					targetWindow = window.opener ? window.opener : window;

					targetWindow.BX.onCustomEvent(
						'OnMailOAuthBCompleted',
						[
							'<?=\CUtil::jsEscape($this->getStoredUid()) ?>',
							'<?=\CUtil::jsEscape($this->getUrl()) ?>',
							<?=$this->getPublicUserData()->getJson() ?>
						]
					);

					if (targetWindow !== window)
					{
						window.close();
					}

				</script>

				<?
			}
			else if ($context === self::MOBILE_TYPE)
			{
				$params = http_build_query([
					'storedUid' => \CUtil::jsEscape($this->getStoredUid()),
					'email' => $this->getPublicUserData()->getEmail(),
				]);
				header('Location: bitrix24://?'.$params);
			}
        }
		else
		{
			// The provider returned a code but the token exchange did not produce tokens:
			// without this branch the response body stays empty and the user sees a blank window.
			$this->renderError($state, 'token_exchange_failed');
		}
    }
}
