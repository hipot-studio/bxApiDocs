<?php

namespace Bitrix\Mail\Helper\OAuth;

use Bitrix\Main;
use Bitrix\Mail;
use Bitrix\Mail\Helper\Mailbox\OAuthFailureContext;
use Bitrix\Mail\Internal\Service\Mailbox\Avatar\ProviderRequestDeadline;

class Google extends Mail\Helper\OAuth
{

	protected function __construct()
	{
		$this->oauthEntity = new GoogleInterface;

		$this->oauthEntity->setScope(array(
			'email',
			'https://mail.google.com/',
		));
	}

	protected function check()
	{
		$provider = new \CSocServGoogleOAuth;

		return $provider->checkSettings();
	}

	protected function mapUserData(array $userData)
	{
		return array(
			'email' => $userData['email'],
			'first_name' => $userData['given_name'],
			'last_name' => $userData['family_name'],
			'full_name' => $userData['name'],
			'image' => $userData['picture'],
			'error' => $userData['error']['message'],
		);
	}

	public static function getServiceName()
	{
		return 'google';
	}

	public function getControllerUrl()
	{
		return \CSocServAuth::getControllerUrl();
	}

	protected function limitProfileRequest(int $seconds): void
	{
		$this->oauthEntity->setProfileTimeout($seconds);
	}

	protected function limitRequestsBy(ProviderRequestDeadline $deadline): void
	{
		$this->oauthEntity->setRequestDeadline($deadline);
	}

}

if (Main\Loader::includeModule('socialservices'))
{
	class GoogleInterface extends \CGoogleOAuthInterface
	{
		private ?OAuthFailureContext $lastRefreshFailure = null;
		private bool $refreshInProgress = false;
		private ?int $profileTimeout = null;
		private ?ProviderRequestDeadline $requestDeadline = null;

		public function getLastRefreshFailure(): ?OAuthFailureContext
		{
			return $this->lastRefreshFailure;
		}

		public function getNewAccessToken($refreshToken = false, $userId = 0, $save = false)
		{
			$this->lastRefreshFailure = null;
			$this->refreshInProgress = true;
			try
			{
				$result = parent::getNewAccessToken($refreshToken, $userId, $save);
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

		/**
		 * Seconds the profile request waits for the connection and for each read of the answer, when given; it never
		 * lengthens the own waits of the entity, and the requests for tokens keep them.
		 */
		public function setProfileTimeout(?int $seconds): void
		{
			$this->profileTimeout = $seconds;
		}

		/**
		 * The moment the requests for tokens and for the profile have to end by, when given: they are then sent by
		 * the own client of the entity under limits that fit what is left, and not at all once it is spent.
		 */
		public function setRequestDeadline(?ProviderRequestDeadline $deadline): void
		{
			$this->requestDeadline = $deadline;
		}

		public function GetCurrentUser()
		{
			// Under a deadline a profile without a token is not asked for: the answer could only be a refusal.
			if ($this->requestDeadline !== null && empty($this->access_token) && empty($this->idTokenAuth))
			{
				return false;
			}

			if ($this->profileTimeout === null)
			{
				return parent::GetCurrentUser();
			}

			$httpTimeout = $this->httpTimeout;
			$this->httpTimeout = min($httpTimeout, $this->profileTimeout);
			try
			{
				return parent::GetCurrentUser();
			}
			finally
			{
				$this->httpTimeout = $httpTimeout;
			}
		}

		/**
		 * Under a deadline, the request of the transport — the renewal of the token and the profile — is sent by
		 * a client whose waits fit what is left and whose answer is cut once another wait could pass the deadline;
		 * a spent deadline sends nothing and answers as an unreadable answer does. Like the transport, the request
		 * waits no longer than the own wait of the entity. Unlike it, nothing is logged: the debug log of the
		 * transport records the address of the request, and the token with it.
		 */
		protected function getDecodedJson($url, $postData = null)
		{
			if ($this->requestDeadline === null && !$this->refreshInProgress)
			{
				return parent::getDecodedJson($url, $postData);
			}

			$bounded = $this->requestDeadline?->bound(
				fn(): Main\Web\HttpClient => $this->createRequestClient(),
				(int)$this->httpTimeout,
				(int)$this->httpTimeout,
			);
			if ($bounded === null && $this->requestDeadline !== null)
			{
				if ($this->refreshInProgress)
				{
					$this->lastRefreshFailure = Mail\Helper\OAuth::createRefreshFailure('google', [], null, true);
				}

				return [];
			}
			$client = $bounded[0] ?? $this->createRequestClient()
				->setTimeout((int)$this->httpTimeout)
				->setStreamTimeout((int)$this->httpTimeout);
			$body = isset($postData) ? $client->post($url, $postData) : $client->get($url);

			try
			{
				$response = is_string($body) ? Main\Web\Json::decode($body) : [];
			}
			catch (Main\ArgumentException)
			{
				$response = [];
			}
			$response = is_array($response) ? $response : [];
			if ($this->refreshInProgress)
			{
				$this->lastRefreshFailure = Mail\Helper\OAuth::createRefreshFailure(
					'google', $response, $client, $body === false,
				);
			}

			return $response;
		}

		protected function createRequestClient(): Main\Web\HttpClient
		{
			return new Main\Web\HttpClient();
		}

	}
}
