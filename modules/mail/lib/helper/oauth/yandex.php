<?php

namespace Bitrix\Mail\Helper\OAuth;

use Bitrix\Main;
use Bitrix\Mail;
use Bitrix\Mail\Internal\Service\Mailbox\Avatar\ProviderRequestDeadline;

class Yandex extends Mail\Helper\OAuth
{
	/** Profile key read only by the import of the portrait: the account has none, `image` leads to a stub. */
	public const IMAGE_IS_STUB = 'image_is_stub';

	protected function __construct()
	{
		$this->oauthEntity = new YandexInterface;
	}

	protected function check()
	{
		$provider = new \CSocServYandexAuth;

		return $provider->checkSettings();
	}

	protected function mapUserData(array $userData)
	{
		$profile = array(
			'email' => $userData['default_email'],
			'first_name' => $userData['first_name'],
			'last_name' => $userData['last_name'],
			'full_name' => $userData['real_name'],
			//'error' => $data['error']['message'],
		);

		// The identifier becomes the path of the address, so only the shape Yandex answers with is taken.
		$portraitId = $userData['default_avatar_id'] ?? null;
		if (is_string($portraitId) && preg_match('#^[A-Za-z0-9_-]+(?:/[A-Za-z0-9_-]+)*$#D', $portraitId) === 1)
		{
			$profile['image'] = sprintf('https://avatars.yandex.net/get-yapic/%s/islands-middle', $portraitId);
		}

		// Without a portrait the address still leads to a generated stub: it may be shown, never imported.
		if (filter_var($userData['is_avatar_empty'] ?? false, FILTER_VALIDATE_BOOLEAN))
		{
			$profile[self::IMAGE_IS_STUB] = true;
		}

		return $profile;
	}

	public static function getServiceName()
	{
		return 'yandex';
	}

	public function getControllerUrl()
	{
		return \CSocServYandexAuth::CONTROLLER_URL;
	}

	protected function limitProfileRequest(int $seconds): void
	{
		$this->oauthEntity->setProfileTimeout($seconds);
	}

	/** The token of Yandex is never renewed here, so only the profile request is ended by the deadline. */
	protected function limitRequestsBy(ProviderRequestDeadline $deadline): void
	{
		$this->oauthEntity->setRequestDeadline($deadline);
	}

}

if (Main\Loader::includeModule('socialservices'))
{
	class YandexInterface extends \CYandexOAuthInterface
	{
		private ?int $profileTimeout = null;
		private ?ProviderRequestDeadline $requestDeadline = null;

		public function getStorageTokens()
		{
			return false;
		}

		public function getTokenData()
		{
			return array(
				'access_token' => $this->access_token,
				'refresh_token' => $this->refresh_token,
				'expires_in' => $this->accessTokenExpires,
			);
		}

		public function getNewAccessToken($refreshToken = false, $userId = 0, $save = false)
		{
			return false;
		}

		/**
		 * Seconds the profile request waits for the connection and for each read of the answer, when given:
		 * socialservices reads the profile of Yandex with the default waits of HttpClient, 30 and 60 seconds.
		 */
		public function setProfileTimeout(?int $seconds): void
		{
			$this->profileTimeout = $seconds;
		}

		/**
		 * The moment the profile request has to end by, when given: its waits then fit what is left, its answer is
		 * cut once another wait could pass the deadline, and a spent deadline sends nothing.
		 */
		public function setRequestDeadline(?ProviderRequestDeadline $deadline): void
		{
			$this->requestDeadline = $deadline;
		}

		/**
		 * Under a limit or a deadline, a copy of \CYandexOAuthInterface::GetCurrentUser(): the parent asks with
		 * an HttpClient of default waits and takes no limit from outside. The copy keeps its request and the shape
		 * of its answer, but on an empty answer `[]` it returns false, while the parent returns an array holding only
		 * the tokens. The portrait does not care, as neither has a photo address. Minor differences remain too:
		 * the copy logs one record for any unusable answer (the parent logs none on `[]` and two on an undecoded
		 * one), and on a scalar JSON answer it returns false, while the parent returns that scalar.
		 * Like the parent, the copy keeps off getDecodedJson(), whose debug log records the address with the token.
		 * The copy is not tied to the parent by a test, so reconcile it by hand when the parent changes; once
		 * socialservices applies httpTimeout to this request and lets a deadline cut it, the override should go.
		 *
		 * @see \CYandexOAuthInterface::GetCurrentUser()
		 */
		public function GetCurrentUser()
		{
			if (($this->profileTimeout === null && $this->requestDeadline === null) || $this->access_token === false)
			{
				return parent::GetCurrentUser();
			}

			$timeout = $this->profileTimeout ?? (int)$this->httpTimeout;
			$options = ['socketTimeout' => $timeout, 'streamTimeout' => $timeout];
			if ($this->requestDeadline === null)
			{
				$client = $this->createProfileClient($options);
			}
			else
			{
				$bounded = $this->requestDeadline->bound(
					fn(): Main\Web\HttpClient => $this->createProfileClient($options),
					$timeout,
					$timeout,
				);
				if ($bounded === null)
				{
					return false;
				}
				[$client] = $bounded;
			}
			$body = $client->get(
				self::USERINFO_URL . '?format=json&oauth_token=' . urlencode((string)$this->access_token),
			);

			try
			{
				$result = is_string($body) ? Main\Web\Json::decode($body) : null;
			}
			catch (Main\ArgumentException)
			{
				$result = null;
			}

			if (!is_array($result) || $result === [])
			{
				$this->logger->error('oauth.user.fetch_failed', [
					'reason' => 'invalid_response',
				]);

				return false;
			}

			$result['access_token'] = $this->access_token;
			$result['refresh_token'] = $this->refresh_token;
			$result['expires_in'] = $this->accessTokenExpires;

			return $result;
		}

		protected function createProfileClient(array $options): Main\Web\HttpClient
		{
			return new Main\Web\HttpClient($options);
		}

	}
}
