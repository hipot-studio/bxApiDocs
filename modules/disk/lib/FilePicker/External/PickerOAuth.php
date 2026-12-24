<?php

declare(strict_types=1);

namespace Bitrix\Disk\FilePicker\External;

use Bitrix\Disk\Document\DocumentHandler;
use Bitrix\Main\Application;
use Bitrix\Main\Context;
use Bitrix\Main\Config\Feature;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Engine\UrlManager;
use Bitrix\Main\Event;
use Bitrix\Main\EventManager;
use Bitrix\Main\HttpResponse;
use Bitrix\Main\Loader;
use Bitrix\Main\ORM;
use Bitrix\Socialservices\OAuth\StateService;
use Bitrix\Socialservices\UserTable;

final class PickerOAuth
{
	private const RETURN_ACTION = 'disk.api.filePicker.externalOAuthReturn';
	private const MARKER = 'disk_picker_flow';
	private const INTENT_TIMEOUT = 600;
	private const TOKEN_FIELDS = ['OATOKEN', 'OATOKEN_EXPIRES', 'REFRESH_TOKEN', 'PERMISSIONS', 'OASECRET'];
	private const CALLBACKS = [
		'/bitrix/tools/oauth/box.php' => 'Box',
		'/bitrix/tools/oauth/dropbox.php' => 'Dropbox',
		'/bitrix/tools/oauth/google.php' => 'GoogleOAuth',
		'/bitrix/tools/oauth/liveid.php' => 'LiveIDOAuth',
		'/bitrix/tools/oauth/office365.php' => 'Office365',
		'/bitrix/tools/oauth/yandex.php' => 'YandexOAuth',
	];

	private static bool $googleProxyCallbackRunning = false;

	private bool $nativeGoogle = false;

	private ?int $createdId = null;
	private ?array $connection = null;
	private ?ExternalConnectionLock $mutationLock = null;

	private function __construct(
		private readonly int $userId,
		private readonly string $serviceId,
		private readonly SocialservicesConnectionGateway $gateway,
	)
	{
	}

	public static function start(
		int $userId,
		string $serviceId,
		DocumentHandler $handler,
		bool $nativeGoogle = false,
	): string
	{
		if (!self::isRegistered())
		{
			throw new ConnectionException('OAUTH_INITIALIZATION_FAILED');
		}

		$connection = (new SocialservicesConnectionGateway($userId))->findAuthorizationConnection($serviceId);
		$nonce = bin2hex(random_bytes(16));
		$returnParams = [self::MARKER => $nonce];
		if ($nativeGoogle)
		{
			if ($serviceId !== 'GoogleOAuth')
			{
				throw new ConnectionException('INVALID_PROVIDER');
			}
			$returnParams['nativeGoogle'] = 'Y';
		}
		$returnUrl = UrlManager::getInstance()->create(self::RETURN_ACTION, $returnParams);
		$url = $handler->getPickerAuthorizationUrl($returnUrl->getUri());
		if ($url === '')
		{
			throw new ConnectionException('OAUTH_INITIALIZATION_FAILED');
		}

		Application::getInstance()->getSession()->set(self::sessionKey($serviceId), [
			'nonce' => $nonce,
			'userId' => $userId,
			'expiresAt' => time() + self::INTENT_TIMEOUT,
			'connection' => $connection,
			'nativeGoogle' => $nativeGoogle,
		]);

		return $url;
	}

	private static function isRegistered(): bool
	{
		if (!defined(\CSocServAuth::class . '::BEFORE_OAUTH_CALLBACK_EVENT'))
		{
			return false;
		}

		$handlers = EventManager::getInstance()->findEventHandlers(
			'socialservices',
			\CSocServAuth::BEFORE_OAUTH_CALLBACK_EVENT,
		);
		foreach ($handlers as $handler)
		{
			if (
				($handler['TO_MODULE_ID'] ?? '') === 'disk'
				&& ltrim($handler['TO_CLASS'] ?? '', '\\') === self::class
				&& ($handler['TO_METHOD'] ?? '') === 'onBeforeOAuthCallback'
			)
			{
				return true;
			}
		}

		return false;
	}

	public static function onBeforeOAuthCallback(Event $event): void
	{
		if (self::$googleProxyCallbackRunning)
		{
			return;
		}

		$redirectUrl = $event->getParameter('redirectUrl');
		if (!is_string($redirectUrl))
		{
			return;
		}

		$path = Context::getCurrent()->getRequest()->getRequestedPage();
		$serviceId = self::CALLBACKS[$path] ?? null;
		$guarded = self::guardCallback(
			$redirectUrl,
			$serviceId === $event->getParameter('serviceId') ? $serviceId : null,
		);

		if ($guarded && $serviceId === 'GoogleOAuth' && \CSocServGoogleProxyOAuth::isProxyAuth())
		{
			self::$googleProxyCallbackRunning = true;
			try
			{
				(new GoogleProxyOAuth())->Authorize();
			}
			finally
			{
				self::$googleProxyCallbackRunning = false;
			}

			Application::getInstance()->end();
		}
	}

	// An OAuth dialog may already be open when the code arrives before the database migration.
	public static function onBeforeProlog(): void
	{
		$state = $_REQUEST['state'] ?? null;
		if (!is_string($state) || $state === '')
		{
			return;
		}

		$path = Context::getCurrent()->getRequest()->getRequestedPage();
		if (!str_starts_with($path, '/bitrix/tools/oauth/') && !isset($_REQUEST['auth_service_id']))
		{
			return;
		}
		if (!Loader::includeModule('socialservices') || self::isRegistered())
		{
			return;
		}

		$redirectUrl = StateService::getInstance()->getPayload($state)['redirect_url'] ?? null;
		if (is_string($redirectUrl))
		{
			self::guardCallback($redirectUrl, self::CALLBACKS[$path] ?? null);
		}
	}

	private static function guardCallback(string $redirectUrl, ?string $serviceId): bool
	{
		parse_str((string)parse_url($redirectUrl, PHP_URL_QUERY), $params);
		if (!array_key_exists(self::MARKER, $params) || ($params['action'] ?? '') !== self::RETURN_ACTION)
		{
			return false;
		}

		$userId = (int)CurrentUser::get()->getId();
		if ($serviceId === null || $userId <= 0)
		{
			self::sendFailure();

			return false;
		}

		$gateway = new SocialservicesConnectionGateway($userId);
		$guard = new self($userId, $serviceId, $gateway);
		if (!$guard->consumeIntent($params[self::MARKER]))
		{
			self::sendFailure();

			return false;
		}

		if (!$guard->canConnect())
		{
			self::sendFailure();

			return false;
		}

		$guard->protectAssociation();

		return true;
	}

	private function consumeIntent(mixed $nonce): bool
	{
		$session = Application::getInstance()->getSession();
		$key = self::sessionKey($this->serviceId);
		$intent = $session->get($key);
		if (!is_string($nonce) || !is_array($intent) || !hash_equals($intent['nonce'], $nonce))
		{
			return false;
		}

		$session->remove($key);

		$this->connection = $intent['connection'] ?? null;
		$this->nativeGoogle = ($intent['nativeGoogle'] ?? false) === true && $this->serviceId === 'GoogleOAuth';

		return $intent['userId'] === $this->userId && $intent['expiresAt'] > time();
	}

	private function canConnect(bool $checkUniqueKey = true): bool
	{
		try
		{
			return ($this->nativeGoogle || ExternalSourceProvider::isEnabled($this->userId))
				&& !\CSocServAuth::isSplitDenied()
				&& (!$checkUniqueKey || \CSocServAuthManager::CheckUniqueKey(false))
				&& (new ExternalSourceProvider($this->userId))->isServiceAvailable($this->serviceId)
				&& $this->gateway->findAuthorizationConnection($this->serviceId) === $this->connection
			;
		}
		catch (\Throwable)
		{
			return false;
		}
	}

	private function protectAssociation(): void
	{
		// The native callback owns the code exchange. Only its writes for this request are restricted.
		EventManager::getInstance()->addEventHandlerCompatible(
			'socialservices',
			'OnBeforeSocServUserAuthorize',
			fn ($service, array &$fields): bool => $this->beforeAuthorize($fields),
		);

		$events = ORM\EventManager::getInstance();
		$events->addEventHandler(UserTable::class, UserTable::EVENT_ON_BEFORE_ADD, $this->beforeAdd(...));
		$events->addEventHandler(UserTable::class, UserTable::EVENT_ON_AFTER_ADD, $this->afterAdd(...));
		$events->addEventHandler(UserTable::class, UserTable::EVENT_ON_BEFORE_UPDATE, $this->beforeUpdate(...));
		$events->addEventHandler(UserTable::class, UserTable::EVENT_ON_BEFORE_DELETE, self::denyMutation(...));
	}

	private function beforeAuthorize(array &$fields): bool
	{
		if (!$this->canAuthorize($fields) || !$this->acquireMutationLock() || !$this->canAuthorize($fields))
		{
			return false;
		}

		if ($this->connection !== null)
		{
			$allowed = [...self::TOKEN_FIELDS, 'USER_ID', 'XML_ID', 'EXTERNAL_AUTH_ID'];
			$fields = array_intersect_key($fields, array_flip($allowed));
		}

		return true;
	}

	private function canAuthorize(array $fields): bool
	{
		if (($fields['EXTERNAL_AUTH_ID'] ?? null) !== $this->serviceId || empty($fields['XML_ID'])
			|| (isset($fields['USER_ID']) && (int)$fields['USER_ID'] !== $this->userId)
		)
		{
			return false;
		}

		try
		{
			if ($this->connection !== null)
			{
				return (string)$fields['XML_ID'] === $this->connection['XML_ID']
					&& $this->gateway->findAuthorizationConnection($this->serviceId) === $this->connection
				;
			}

			return $this->createdId === null
				&& $this->gateway->findConnection($this->serviceId) === null
				&& !UserTable::getRow([
					'filter' => ['=XML_ID' => $fields['XML_ID'], '=EXTERNAL_AUTH_ID' => $this->serviceId],
					'select' => ['ID'],
				])
			;
		}
		catch (\Throwable)
		{
			return false;
		}
	}

	private function beforeAdd(ORM\Event $event): ?ORM\EventResult
	{
		$fields = $event->getParameter('fields');
		return $this->connection === null
			&& (int)($fields['USER_ID'] ?? 0) === $this->userId
			&& $this->canAuthorize($fields)
			&& $this->acquireMutationLock()
			&& $this->canAuthorize($fields)
			? null
			: self::denyMutation()
		;
	}

	private function afterAdd(ORM\Event $event): void
	{
		$this->createdId = (int)$event->getParameter('primary')['ID'];
	}

	private function beforeUpdate(ORM\Event $event): ?ORM\EventResult
	{
		$fields = $event->getParameter('fields');
		$allowed = self::TOKEN_FIELDS;
		$allowedId = $this->connection['ID'] ?? $this->createdId;
		try
		{
			$matches = $this->connection === null
				|| $this->gateway->findAuthorizationConnection($this->serviceId) === $this->connection
			;
		}
		catch (\Throwable)
		{
			$matches = false;
		}

		if (!$matches || $allowedId === null || (string)$allowedId !== (string)$event->getParameter('primary')['ID'])
		{
			return self::denyMutation();
		}

		$extraFields = array_diff(array_keys($fields), $allowed);
		if ($extraFields === [])
		{
			return $this->acquireMutationLock() ? null : self::denyMutation();
		}

		$profileFields = ['LOGIN', 'NAME', 'LAST_NAME', 'EMAIL', 'PERSONAL_PHOTO', 'PERSONAL_WWW', 'SITE_ID'];
		$identityFields = ['USER_ID', 'XML_ID', 'EXTERNAL_AUTH_ID'];
		if ($this->connection === null
			|| (int)($fields['USER_ID'] ?? 0) !== $this->userId
			|| ($fields['XML_ID'] ?? null) !== $this->connection['XML_ID']
			|| ($fields['EXTERNAL_AUTH_ID'] ?? null) !== $this->serviceId
			|| array_diff($extraFields, $identityFields, $profileFields) !== []
		)
		{
			return self::denyMutation();
		}

		if (!$this->acquireMutationLock())
		{
			return self::denyMutation();
		}

		$result = new ORM\EventResult();
		$result->unsetFields(array_values($extraFields));

		return $result;
	}

	private function acquireMutationLock(): bool
	{
		if ($this->mutationLock !== null)
		{
			return true;
		}

		try
		{
			$lock = ExternalConnectionLock::acquire($this->userId, $this->serviceId);
			if ($lock === null)
			{
				return false;
			}

			// Network calls may outlive the cached feature configuration and the original association.
			if (!$this->nativeGoogle)
			{
				Feature::clearCache();
			}
			if (!$this->canConnect(false))
			{
				$lock->release();

				return false;
			}
		}
		catch (\Throwable)
		{
			($lock ?? null)?->release();

			return false;
		}

		$this->mutationLock = $lock;
		register_shutdown_function($lock->release(...));

		return true;
	}

	private static function denyMutation(): ORM\EventResult
	{
		$result = new ORM\EventResult();
		$result->addError(new ORM\EntityError('This OAuth connection cannot be changed.'));

		return $result;
	}

	private static function sessionKey(string $serviceId): string
	{
		return 'disk.externalPicker.oauth.' . $serviceId;
	}

	private static function sendFailure(): void
	{
		$url = UrlManager::getInstance()->create(self::RETURN_ACTION, ['auth_service_error' => 'connection_unavailable']);
		$response = (new HttpResponse())->setStatus(302)->addHeader('Location', $url->getUri());
		Application::getInstance()->end(0, $response);
	}
}
