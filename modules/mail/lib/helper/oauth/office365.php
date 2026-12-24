<?php

namespace Bitrix\Mail\Helper\OAuth;

use Bitrix\Main;
use Bitrix\Mail;
use Bitrix\Mail\Helper\Mailbox\OAuthFailureContext;
use Bitrix\Main\ArgumentException;

class Office365 extends Mail\Helper\OAuth
{
	/**
	 * Reads and the write of the token row under the lock, on top of the exchange with Microsoft.
	 */
	private const TOKEN_LOCK_WAIT_MARGIN_SECONDS = 5;

	protected function __construct()
	{
		$this->oauthEntity = new Office365Interface(
			\CSocServOffice365OAuth::getOption('office365_appid'),
			\CSocServOffice365OAuth::getOption('office365_appsecret')
		);

		// get graph universal scopes, for user profile read access
		$this->oauthEntity->setScope($this->oauthEntity->getGraphScopes());
	}

	protected function check()
	{
		$provider = new \CSocServOffice365OAuth;

		return $provider->checkSettings();
	}

	protected function mapUserData(array $userData)
	{
		return array(
			'email' => $userData['email'],
			'first_name' => $userData['first_name'],
			'last_name' => $userData['last_name'],
			'full_name' => $userData['name'],
			'image' => $userData['image'],
			'error' => $userData['error_description'],
			'userPrincipalName' => $userData['userPrincipalName'] ?? '',
		);
	}

	public static function getServiceName()
	{
		return 'office365';
	}

	public function getControllerUrl()
	{
		return \CSocServOffice365OAuth::getControllerUrl();
	}

	protected function getProviderRefreshErrorCode(): string
	{
		return $this->oauthEntity->getLastRefreshProviderErrorCode();
	}

	protected function getProviderRefreshMicrosoftErrorCodes(): array
	{
		return $this->oauthEntity->getLastRefreshMicrosoftErrorCodes();
	}

	protected function getProviderRefreshErrorStage(): string
	{
		return $this->oauthEntity->getLastRefreshProviderErrorStage();
	}

	/**
	 * IMAP, SMTP and the callback renew one connection side by side, and Microsoft rotates the
	 * refresh token, so its refresh and callback take turns.
	 */
	protected function requiresTokenLock(): bool
	{
		return true;
	}

	/**
	 * A competitor waits out the longest exchange with the token endpoint the holder can be in,
	 * refresh and callback alike (Office365Interface::getTokenEndpointWorstCaseSeconds()), plus
	 * the margin: a slow endpoint then costs the competitor a wait, not a refusal with a failed
	 * check of the mailbox. Nothing else is asked of Microsoft under the lock: the callback reads
	 * the profile once the lock is released. The timeout stays within
	 * TokenLock::MAX_TIMEOUT_SECONDS, or the lock would cut it short.
	 */
	protected function getTokenLockTimeoutSeconds(): int
	{
		return Office365Interface::getTokenEndpointWorstCaseSeconds() + self::TOKEN_LOCK_WAIT_MARGIN_SECONDS;
	}

}

if (Main\Loader::includeModule('socialservices'))
{
	class_exists('CSocServOffice365OAuth');

	class Office365Interface extends \COffice365OAuthInterface
	{
		/**
		 * Version of outlook resource api (part of url)
		 */
		const OUTLOOK_API_VERSION = "/v2.0";

		/**
		 * Resource for outlook token
		 */
		const OUTLOOK_RESOURCE = "https://outlook.office.com/api";

		public const ERROR_STAGE_SCOPED = 'scoped';
		public const ERROR_STAGE_LEGACY = 'legacy';
		public const ERROR_STAGE_NONE = 'none';

		/**
		 * Timeouts of one request to the token endpoint: the connect, and the silence of the
		 * endpoint once connected. The token lock of the UID is held through the whole renewal
		 * and through the exchange of the callback, and the token endpoint is the only thing
		 * asked under it, so these bound how long the holder keeps it, and the lock wait of a
		 * competitor (Office365::getTokenLockTimeoutSeconds()) is derived from them rather than
		 * guessed. The defaults of HttpClient (30 and 60 seconds) would let one holder keep the
		 * lock for three minutes.
		 */
		public const TOKEN_ENDPOINT_SOCKET_TIMEOUT_SECONDS = 10;
		public const TOKEN_ENDPOINT_STREAM_TIMEOUT_SECONDS = 20;

		/**
		 * Requests to the token endpoint under one hold of the lock: a renewal asks for the mail
		 * scopes first and falls back to the scope-less request second; a callback exchanges
		 * the code first and switches the token to the mail scopes second. Neither asks more
		 * often.
		 */
		public const TOKEN_ENDPOINT_MAX_REQUESTS_UNDER_LOCK = 2;

		private const MAX_MICROSOFT_ERROR_CODES = 5;
		private const MAX_MICROSOFT_ERROR_CODE_DIGITS = 10;
		private const MAX_DESCRIPTION_BYTES = 4096;

		private ?OAuthFailureContext $lastRefreshFailure = null;
		private bool $refreshInProgress = false;
		private string $lastRefreshProviderErrorCode = '';
		/** @var array<int, int> */
		private array $lastRefreshMicrosoftErrorCodes = [];
		private string $lastRefreshProviderErrorStage = self::ERROR_STAGE_NONE;

		/**
		 * The Graph-scoped access token of the code just exchanged, kept for the profile: it is
		 * read with this token once the lock is released, so the token endpoint is not asked
		 * again for it. Null while the tokens come from the storage.
		 */
		private ?string $profileAccessToken = null;

		public function getLastRefreshFailure(): ?OAuthFailureContext
		{
			return $this->lastRefreshFailure;
		}

		public function getStorageTokens()
		{
			return false;
		}

		/**
		 * Provider error code of the refused first step, reduced to an identifier.
		 *
		 * @return string
		 */
		public function getLastRefreshProviderErrorCode(): string
		{
			return $this->lastRefreshProviderErrorCode;
		}

		/**
		 * Numeric codes of Microsoft (AADSTS) of the last failed renewal, at most five.
		 *
		 * @return array<int, int>
		 */
		public function getLastRefreshMicrosoftErrorCodes(): array
		{
			return $this->lastRefreshMicrosoftErrorCodes;
		}

		/**
		 * The step the diagnosis of the last failed renewal comes from: scoped, legacy or none.
		 *
		 * @return string
		 */
		public function getLastRefreshProviderErrorStage(): string
		{
			return $this->lastRefreshProviderErrorStage;
		}

		/**
		 * Exchanges the code for the tokens of the mailbox: the exchange itself, then the switch
		 * of the access token to the mail scopes. The callback holds the token lock through this
		 * method, so both requests go to the token endpoint through the bounded client, while
		 * the base transport would ask with the defaults of HttpClient. The token of the exchange
		 * is kept for the profile, which getCurrentUser() reads after the lock is released.
		 *
		 * @param string|false $redirect_uri Redirect URI of the authorization, the default one when false.
		 * @return bool
		 */
		public function getAccessToken($redirect_uri = false)
		{
			$this->profileAccessToken = null;

			if (empty($this->code) || empty($this->appID) || empty($this->appSecret))
			{
				return false;
			}

			if ($redirect_uri === false)
			{
				$redirect_uri = isModuleInstalled('bitrix24') && defined('BX24_HOST_NAME')
					? \CSocServOffice365OAuth::getControllerUrl() . '/redirect.php'
					: $this->getRedirectUri();
			}

			$response = $this->decodeTokenResponse($this->postToTokenEndpoint([
				'code' => $this->code,
				'client_id' => $this->appID,
				'client_secret' => $this->appSecret,
				'redirect_uri' => $redirect_uri,
				'grant_type' => 'authorization_code',
				'scope' => implode(' ', array_unique($this->getScope())),
			]));

			if (!$this->applyTokenResponse($response))
			{
				return false;
			}

			$this->profileAccessToken = $this->access_token;
			$this->refreshToOutlookAccessToken();

			return true;
		}

		/**
		 * Renews the mail token in two steps: the mail scopes first, the legacy request second.
		 *
		 * A tenant that does not consent to the mail scopes refuses the first step, and the
		 * second step reproduces today's scope-less request literally - so the worst outcome of
		 * the sequence equals the current behaviour. Refusal reasons are not told apart: the
		 * taxonomy of Microsoft error codes is not ours to rely on.
		 *
		 * @param string $refreshToken Stored refresh token.
		 * @param int $userId Socialservices user ID, used only by the base persistence.
		 * @param bool $save Persist the token into the socialservices user table.
		 * @return bool
		 */
		public function getNewAccessToken($refreshToken, $userId = 0, $save = false)
		{
			$this->lastRefreshFailure = null;
			$this->refreshInProgress = !$save;
			try
			{
				$result = $this->renewAccessToken($refreshToken, $userId, $save);
				if ($result)
				{
					$this->lastRefreshFailure = null;
				}

				return $result;
			}
			finally
			{
				$this->refreshInProgress = false;
			}
		}

		private function renewAccessToken($refreshToken, $userId, $save): bool
		{
			// The diagnosis belongs to the call that is starting, so no path of it keeps the one
			// of the previous call - the persisting branch below included.
			$this->setRefreshDiagnosis('', [], self::ERROR_STAGE_NONE);

			if ($save)
			{
				// Persisting into the socialservices user table stays base behaviour: the mail
				// flow stores tokens itself through Bitrix\Mail\Helper\OAuth.
				return parent::getNewAccessToken($refreshToken, $userId, $save);
			}

			if (empty($this->appID) || empty($this->appSecret) || (string)$refreshToken === '')
			{
				return false;
			}

			$scopedCode = '';
			$scopedMicrosoftCodes = [];
			if (self::isMailScopesRequestEnabled())
			{
				$scopedResponse = $this->requestTokenByRefreshToken($refreshToken, $this->getOutlookScopes());

				if ($this->applyTokenResponse($scopedResponse))
				{
					return true;
				}

				$scopedCode = self::readProviderErrorCode($scopedResponse);
				$scopedMicrosoftCodes = self::readMicrosoftErrorCodes($scopedResponse);
			}

			$legacyResponse = $this->requestTokenByRefreshToken($refreshToken);

			if ($this->applyTokenResponse($legacyResponse))
			{
				// A granted fallback is no refusal, so nothing of the first step is kept.
				return true;
			}

			// The refusal handed out is the one of the terminal step: a first step refused over
			// the scopes says nothing about a refresh token the second step found revoked. A
			// terminal answer that names nothing at all leaves the diagnosis of the first step,
			// which is then the only thing known about the refusal - and the stage says so.
			$legacyCode = self::readProviderErrorCode($legacyResponse);
			$legacyMicrosoftCodes = self::readMicrosoftErrorCodes($legacyResponse);
			if ($legacyCode !== '' || $legacyMicrosoftCodes !== [])
			{
				$this->setRefreshDiagnosis($legacyCode, $legacyMicrosoftCodes, self::ERROR_STAGE_LEGACY);
			}
			elseif ($scopedCode !== '' || $scopedMicrosoftCodes !== [])
			{
				$this->setRefreshDiagnosis($scopedCode, $scopedMicrosoftCodes, self::ERROR_STAGE_SCOPED);
			}

			return false;
		}

		/**
		 * @param array<int, int> $microsoftErrorCodes
		 */
		private function setRefreshDiagnosis(string $providerErrorCode, array $microsoftErrorCodes, string $stage): void
		{
			$this->lastRefreshProviderErrorCode = $providerErrorCode;
			$this->lastRefreshMicrosoftErrorCodes = $microsoftErrorCodes;
			$this->lastRefreshProviderErrorStage = $stage;
		}

		/**
		 * Numeric codes of Microsoft named by an answer: the structured `error_codes` first, and
		 * only without a valid one there the AADSTS numbers of the head of the description.
		 *
		 * The description is free text that can quote the token it refused, so nothing of it is
		 * kept but the digits; a value of the list that is not a plain positive number of up to
		 * ten digits is skipped.
		 *
		 * @param array $response Decoded response.
		 * @return array<int, int> At most five unique codes, in the order of the answer.
		 */
		private static function readMicrosoftErrorCodes(array $response): array
		{
			$digitsPattern = '/^[0-9]{1,' . self::MAX_MICROSOFT_ERROR_CODE_DIGITS . '}$/';
			$candidates = [];

			$errorCodes = $response['error_codes'] ?? null;
			if (is_array($errorCodes) && array_is_list($errorCodes))
			{
				foreach ($errorCodes as $errorCode)
				{
					if (is_int($errorCode) || is_string($errorCode))
					{
						$candidates[] = (string)$errorCode;
					}
				}
			}

			$codes = self::boundMicrosoftErrorCodes($candidates, $digitsPattern);
			if ($codes !== [])
			{
				return $codes;
			}

			$description = $response['error_description'] ?? null;
			if (!is_string($description))
			{
				return [];
			}

			preg_match_all(
				'/AADSTS([0-9]{1,' . self::MAX_MICROSOFT_ERROR_CODE_DIGITS . '})(?![0-9])/',
				substr($description, 0, self::MAX_DESCRIPTION_BYTES),
				$matches,
			);

			return self::boundMicrosoftErrorCodes($matches[1], $digitsPattern);
		}

		/**
		 * @param array<int, string> $candidates
		 * @return array<int, int>
		 */
		private static function boundMicrosoftErrorCodes(array $candidates, string $digitsPattern): array
		{
			$codes = [];
			foreach ($candidates as $candidate)
			{
				if (!preg_match($digitsPattern, $candidate) || (int)$candidate <= 0)
				{
					continue;
				}

				$codes[(int)$candidate] = (int)$candidate;
				if (count($codes) === self::MAX_MICROSOFT_ERROR_CODES)
				{
					break;
				}
			}

			return array_values($codes);
		}

		/**
		 * Whether the renewal asks for the mail scopes before the scope-less request.
		 *
		 * The option ~disable_microsoft_oauth_mail_scopes exists for a mass refusal of tenants:
		 * set to Y, it returns the renewal to the single request it made before, and does so
		 * without a deployment. Follows the option of the SMTP authorization of the same provider,
		 * Mail\Helper\Mailbox\MailboxConnector::isOauthSmtpEnabled().
		 *
		 * @return bool
		 */
		private static function isMailScopesRequestEnabled(): bool
		{
			return Main\Config\Option::get('mail', '~disable_microsoft_oauth_mail_scopes') !== 'Y';
		}

		/**
		 * Error code of an answer, taken only when the provider named it as a string: a code
		 * arriving as an array or an object names nothing usable.
		 *
		 * @param array $response Decoded response.
		 * @return string Code reduced to an identifier, empty when none was named.
		 */
		private static function readProviderErrorCode(array $response): string
		{
			$errorCode = $response['error'] ?? null;

			return is_string($errorCode) ? Mail\Helper\OAuth::sanitizeProviderErrorCode($errorCode) : '';
		}

		/**
		 * Use refresh token to get outlook scopes, compatible with graph scopes
		 *
		 * @return void
		 */
		private function refreshToOutlookAccessToken(): void
		{
			$this->refreshWithScopes($this->getOutlookScopes());
		}

		/**
		 * Outlook scopes, that give Outlook email address, instead of profile email address
		 *
		 * @return array|string[]
		 */
		public function getOutlookScopes(): array
		{
			return [
				'offline_access',
				'https://outlook.office.com/IMAP.AccessAsUser.All',
				'https://outlook.office.com/SMTP.Send',
			];
		}

		/**
		 * Get user profile name
		 *
		 * @param string $accessToken Token Graph is asked with.
		 * @param bool $renewOnRefusal Whether a refused token is renewed for the Graph scopes and
		 *                             asked once more; false for the token of a code just exchanged,
		 *                             which the lock does not cover any more.
		 *
		 * @return string
		 */
		private function getGraphPrincipalName(string $accessToken, bool $renewOnRefusal): string
		{
			$jsonResponse = $this->readProfileResource(
				$this->resource . static::VERSION . static::CONTACTS_URL,
				$accessToken,
			);
			try
			{
				$decoded = \Bitrix\Main\Web\Json::decode($jsonResponse);
				if (!empty($decoded['userPrincipalName']) && is_string($decoded['userPrincipalName']))
				{
					return $decoded['userPrincipalName'];
				}
				else if (!empty($decoded['error']) && $renewOnRefusal)
				{
					$this->refreshToGraphAccessToken();
					return $this->getGraphPrincipalName((string)$this->access_token, false);
				}
			}
			catch (ArgumentException $e)
			{
				AddMessage2Log($e->getMessage(), 'mail', 2, true);
			}
			return '';
		}

		/**
		 * Use refresh token to get outlook scopes, compatible with graph scopes
		 *
		 * @return void
		 */
		private function refreshToGraphAccessToken(): void
		{
			$this->refreshWithScopes($this->getGraphScopes());
		}

		/**
		 * Refresh access token with specific scopes
		 *
		 * @param array|string[] $scopes Array of scopes
		 *
		 * @return void
		 */
		private function refreshWithScopes(array $scopes): void
		{
			if (empty($this->refresh_token))
			{
				return;
			}

			$this->applyTokenResponse($this->requestTokenByRefreshToken($this->refresh_token, $scopes));
		}

		/**
		 * Asks the token endpoint for a new token, optionally naming the scopes.
		 *
		 * @param string $refreshToken Refresh token.
		 * @param array|string[] $scopes Requested scopes; an empty list reproduces the base
		 *                               scope-less request.
		 * @return array Decoded response, empty when the endpoint answered nothing usable.
		 */
		private function requestTokenByRefreshToken(string $refreshToken, array $scopes = []): array
		{
			$requestBody = [
				'refresh_token' => $refreshToken,
				'client_id' => $this->appID,
				'client_secret' => $this->appSecret,
				'grant_type' => 'refresh_token',
			];

			if (!empty($scopes))
			{
				$requestBody['scope'] = implode(' ', $scopes);
			}

			return $this->decodeTokenResponse($this->postToTokenEndpoint($requestBody));
		}

		/**
		 * The longest one hold of the token lock can spend on the token endpoint, by a renewal
		 * or by a callback: every request waits out at most the connect and then the silence of
		 * the endpoint, and there are at most two of them. The reads of Graph and Outlook are not
		 * part of it: they come after the lock is released. A competitor for the lock waits at
		 * least this long.
		 *
		 * @return int Seconds.
		 */
		public static function getTokenEndpointWorstCaseSeconds(): int
		{
			return self::TOKEN_ENDPOINT_MAX_REQUESTS_UNDER_LOCK
				* (self::TOKEN_ENDPOINT_SOCKET_TIMEOUT_SECONDS + self::TOKEN_ENDPOINT_STREAM_TIMEOUT_SECONDS);
		}

		/**
		 * The single point where the token endpoint is called, by the renewal and by the
		 * exchange of a code alike, so a test can replace the transport without touching them.
		 *
		 * @param array $requestBody Request body.
		 * @return string|false Raw response body.
		 */
		protected function postToTokenEndpoint(array $requestBody): string|false
		{
			$client = $this->createTokenEndpointClient();
			$body = $client->post(static::TOKEN_URL, $requestBody);
			if ($this->refreshInProgress)
			{
				$this->lastRefreshFailure = Mail\Helper\OAuth::createRefreshFailure(
					'office365', $this->decodeTokenResponse($body), $client, $body === false,
				);
			}

			return $body;
		}

		/**
		 * The client of the token endpoint, with the timeouts the lock wait is derived from.
		 *
		 * @return Main\Web\HttpClient
		 */
		protected function createTokenEndpointClient(): Main\Web\HttpClient
		{
			return (new Main\Web\HttpClient())
				->setTimeout(self::TOKEN_ENDPOINT_SOCKET_TIMEOUT_SECONDS)
				->setStreamTimeout(self::TOKEN_ENDPOINT_STREAM_TIMEOUT_SECONDS);
		}

		/**
		 * The single point where Graph and Outlook are read, so a test can replace the
		 * transport. The reads come after the token lock is released, so they are not part of
		 * the hold the lock wait is derived from.
		 *
		 * @param string $url Resource URL.
		 * @param string $accessToken Token of the audience of the resource.
		 * @return string|false Raw response body.
		 */
		protected function readProfileResource(string $url, string $accessToken): string|false
		{
			$httpClient = new Main\Web\HttpClient();
			$httpClient->setHeader('Authorization', 'Bearer ' . $accessToken);

			return $httpClient->get($url);
		}

		/**
		 * @param string|false $jsonResponse Raw response body.
		 * @return array
		 */
		private function decodeTokenResponse(string|false $jsonResponse): array
		{
			if ($jsonResponse === false || $jsonResponse === '')
			{
				return [];
			}

			try
			{
				$decoded = Main\Web\Json::decode($jsonResponse);
			}
			catch (ArgumentException)
			{
				// The record is ours alone, nothing of the exception goes into it. Today the core
				// reduces the exception to "JSON error: Syntax error [4]" before throwing it
				// (Main\Web\Json::checkException()), so this is a guard, not a leak being fixed: a
				// wording built from a trace would carry the refresh token, which stands as an
				// argument of the frames of the renewal (AC-010).
				AddMessage2Log('Office365: the token endpoint answered a body that is not JSON', 'mail', 0);

				return [];
			}

			return is_array($decoded) ? $decoded : [];
		}

		/**
		 * Takes the tokens of a successful response, keeping the stored refresh token when the
		 * response carries none: Microsoft does not repeat it on every answer, and an empty
		 * assignment would cost the mailbox its only way to renew.
		 *
		 * @param array $response Decoded response.
		 * @return bool True when the response carried an access token.
		 */
		private function applyTokenResponse(array $response): bool
		{
			if (empty($response['access_token']))
			{
				return false;
			}

			$this->access_token = (string)$response['access_token'];
			$this->accessTokenExpires = (int)($response['expires_in'] ?? 0);

			if (!empty($response['refresh_token']))
			{
				$this->refresh_token = (string)$response['refresh_token'];
			}

			return true;
		}

		/**
		 * Get Scopes for graph resource
		 *
		 * @return array|string[]
		 */
		public function getGraphScopes(): array
		{
			return [
				'User.read',
				'offline_access',
				'IMAP.AccessAsUser.All',
				'SMTP.Send',
			];
		}

		public function getTokenData(): array
		{
			return [
				'access_token' => $this->access_token,
				'refresh_token' => $this->refresh_token,
				'expires_in' => Mail\Helper\OAuth::convertTokenExpiresToUnixtimeIfNeed($this->accessTokenExpires),
			];
		}

		/**
		 * The profile of the user: the principal name of Graph and the address of Outlook.
		 *
		 * After a code exchange (getAccessToken()) the entity holds a token of each audience and
		 * the token endpoint is not asked: the callback calls this once the token lock is
		 * released, and a renewal here would rotate the refresh token outside of it. Tokens of the
		 * storage are the mail ones, so Graph refuses them and the endpoint is asked for a token
		 * of each audience in turn.
		 *
		 * @return array|false
		 */
		public function getCurrentUser()
		{
			if (empty($this->access_token))
			{
				return false;
			}

			if ($this->profileAccessToken !== null)
			{
				$userPrincipalName = $this->getGraphPrincipalName($this->profileAccessToken, false);
			}
			else
			{
				$userPrincipalName = $this->getGraphPrincipalName((string)$this->access_token, true);
				$this->refreshToOutlookAccessToken();
			}

			$result = $this->readProfileResource(
				static::OUTLOOK_RESOURCE . static::OUTLOOK_API_VERSION . static::CONTACTS_URL,
				(string)$this->access_token,
			);
			try
			{
				$result = \Bitrix\Main\Web\Json::decode($result);
			}
			catch (ArgumentException $e)
			{
				AddMessage2Log($e->getMessage(), 'mail', 2, true);
				$result = [];
			}

			if(isset($result['EmailAddress']))
			{
				$email = $result['EmailAddress'];
				$emailIsIntended = false;
			}
			else
			{
				global $USER;
				$email = $USER->GetEmail();
				if(is_null($email))
				{
					$email = '';
				}
				$emailIsIntended = true;
			}

			return array_merge(
				[
					'email' => $email,
					'emailIsIntended' => $emailIsIntended,
					'userPrincipalName' => $userPrincipalName,
				],
				$this->getTokenData()
			);
		}

	}
}
