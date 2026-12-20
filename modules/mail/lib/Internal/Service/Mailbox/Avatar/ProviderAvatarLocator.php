<?php

declare(strict_types=1);

namespace Bitrix\Mail\Internal\Service\Mailbox\Avatar;

use Bitrix\Mail\Helper\OAuth;
use Bitrix\Mail\MailboxTable;
use Bitrix\Main\Application;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Main\Web\Uri;

/**
 * Address of the portrait of the account the mailbox is connected with, taken from the profile the
 * module already reads, and answered only when it leads to an image host of that provider: the
 * address comes from outside, and what follows it is a request made by the portal itself.
 */
final class ProviderAvatarLocator
{
	public const ERROR_ACCOUNT_CHANGED = 'MAIL_AVATAR_PROVIDER_ACCOUNT_CHANGED';
	public const ERROR_UNAVAILABLE = 'MAIL_AVATAR_PROVIDER_UNAVAILABLE';
	public const ERROR_NO_IMAGE = 'MAIL_AVATAR_PROVIDER_NO_IMAGE';
	public const ERROR_URL_REJECTED = 'MAIL_AVATAR_PROVIDER_URL_REJECTED';

	/**
	 * Custom data of the ERROR_NO_IMAGE refusal: true only when the provider itself tells that the account
	 * has no portrait; a merely missing address may be a gap of the profile and removes nothing.
	 */
	public const DATA_CONFIRMED_EMPTY = 'confirmedEmpty';

	/**
	 * Seconds the profile request waits for the connection and for each read of the answer, as the download
	 * of the portrait does; the connection of a mailbox reads the profile with the waits of the service.
	 * The wait bounds every read, not the whole answer.
	 */
	public const PROFILE_TIMEOUT = 5;

	/**
	 * Seconds the profile is expected to take: the connection and one read of the answer. An estimate rather
	 * than a bound, since a slow answer may take a wait per read; the renewal of the token of Google comes
	 * before the profile and is not counted here. Under the deadline of a check both end by it.
	 */
	public const PROFILE_TIME_BUDGET = 2 * self::PROFILE_TIMEOUT;

	/** Hosts of the provider matched as they are, without subdomains. */
	private const EXACT_HOSTS = [
		'yandex' => ['avatars.yandex.net', 'avatars.mds.yandex.net'],
	];

	/** Domains matched together with any of their subdomains: the image hosts of Google change over time. */
	private const HOST_DOMAINS = [
		'google' => ['googleusercontent.com'],
	];

	private \Closure $readMailboxMeta;
	private \Closure $readProfile;

	/**
	 * @param \Closure|null $readProfile fn(string $meta, ?ProviderRequestDeadline $deadline): ?array
	 * @param \Closure|null $readUserDataByMeta Replaces OAuth::getUserDataByMeta() under the default
	 * $readProfile, with the same arguments.
	 */
	public function __construct(
		?\Closure $readMailboxMeta = null,
		?\Closure $readProfile = null,
		?\Closure $readUserDataByMeta = null,
	)
	{
		$this->readMailboxMeta = $readMailboxMeta ?? static function (int $mailboxId): ?string {
			$mailbox = MailboxTable::query()
				->setSelect(['PASSWORD'])
				->where('ID', $mailboxId)
				->fetch()
			;

			return is_array($mailbox) ? (string)$mailbox['PASSWORD'] : null;
		};
		$readUserDataByMeta ??= OAuth::getUserDataByMeta(...);
		$this->readProfile = $readProfile ?? static function (
			string $meta,
			?ProviderRequestDeadline $deadline = null,
		) use ($readUserDataByMeta): ?array {
			$profile = $deadline !== null
				? $readUserDataByMeta($meta, true, self::PROFILE_TIMEOUT, $deadline)
				: $readUserDataByMeta($meta, true, self::PROFILE_TIMEOUT)
			;

			return is_array($profile) ? $profile : null;
		};
	}

	/**
	 * Reads the connection of the mailbox, its stored credentials included, and asks no question about
	 * rights: the caller has answered them already. Reachable only behind the access check of
	 * AvatarService::checkChange(), never from a controller on its own.
	 *
	 * The profile is the first request that leaves the portal, so $beforeProfile runs right before it and
	 * never for a connection refused here, nor once the deadline of the check holds no request.
	 *
	 * @param ProviderRequestDeadline|null $deadline the moment the renewal of the token and the profile end by;
	 * null keeps the waits of the profile request alone
	 * @return Result data: array{service: string, account: string, url: string}
	 */
	public function locate(
		int $mailboxId,
		string $expectedAccount,
		?\Closure $beforeProfile = null,
		?ProviderRequestDeadline $deadline = null,
	): Result
	{
		try
		{
			$meta = ($this->readMailboxMeta)($mailboxId);
			$connection = is_string($meta) ? OAuth::parseMeta($meta) : null;
			if (!is_array($connection))
			{
				return $this->failure(self::ERROR_UNAVAILABLE);
			}

			$account = (string)($connection['key'] ?? '');
			if ($account === '' || $account !== $expectedAccount)
			{
				return $this->failure(self::ERROR_ACCOUNT_CHANGED);
			}

			$service = (string)($connection['service'] ?? '');
			if (!self::isSupportedService($service))
			{
				return $this->failure(self::ERROR_UNAVAILABLE);
			}

			if ($deadline !== null && !$deadline->holdsRequest())
			{
				return $this->failure(self::ERROR_UNAVAILABLE);
			}
			if ($beforeProfile !== null)
			{
				$beforeProfile();
			}
			$profile = ($this->readProfile)($meta, $deadline);
			if (!is_array($profile))
			{
				return $this->failure(self::ERROR_UNAVAILABLE);
			}

			$url = is_string($profile['image'] ?? null) ? trim($profile['image']) : '';
			$isStub = ($profile[OAuth\Yandex::IMAGE_IS_STUB] ?? false) === true;
			if ($url === '' || $isStub)
			{
				return $this->failure(self::ERROR_NO_IMAGE, [self::DATA_CONFIRMED_EMPTY => $isStub]);
			}
			if (!self::isAllowedUrl($service, $url))
			{
				return $this->failure(self::ERROR_URL_REJECTED);
			}

			return (new Result())->setData([
				'service' => $service,
				'account' => $account,
				'url' => $url,
			]);
		}
		catch (\Throwable $exception)
		{
			Application::getInstance()->getExceptionHandler()->writeToLog($exception);

			return $this->failure(self::ERROR_UNAVAILABLE);
		}
	}

	/** Also asked about every hop of the download: a redirect leads wherever its answer says. */
	public static function isAllowedUrl(string $service, string $url): bool
	{
		// A control character survives the parsing inside the path, and the address goes on to become
		// a request of the portal; an address of a provider never carries one.
		if ($url === '' || preg_match('/[\x00-\x20\x7F]/', $url) === 1 || !self::isSupportedService($service))
		{
			return false;
		}

		$uri = new Uri($url);
		if (
			$uri->getScheme() !== 'https'
			|| $uri->getPort() !== 443
			|| $uri->getUser() !== ''
			|| $uri->getPass() !== ''
		)
		{
			return false;
		}

		$host = $uri->getHost();
		if (in_array($host, self::EXACT_HOSTS[$service] ?? [], true))
		{
			return true;
		}

		foreach (self::HOST_DOMAINS[$service] ?? [] as $domain)
		{
			if ($host === $domain || str_ends_with($host, '.' . $domain))
			{
				return true;
			}
		}

		return false;
	}

	public static function isSupportedService(string $service): bool
	{
		return isset(self::EXACT_HOSTS[$service]) || isset(self::HOST_DOMAINS[$service]);
	}

	/**
	 * Whether the import has anywhere to take a picture from for a mailbox connected this way: a
	 * connection of another kind, and a provider whose image hosts are unknown here, never answer with one.
	 */
	public static function isSupportedConnection(?string $meta): bool
	{
		$connection = is_string($meta) ? OAuth::parseMeta($meta) : null;

		return is_array($connection) && self::isSupportedService((string)($connection['service'] ?? ''));
	}

	/** Whether the refusal of locate() is the provider telling that the account has no portrait. */
	public static function isConfirmedEmpty(Result $result): bool
	{
		foreach ($result->getErrors() as $error)
		{
			if (
				$error->getCode() === self::ERROR_NO_IMAGE
				&& ($error->getCustomData()[self::DATA_CONFIRMED_EMPTY] ?? false) === true
			)
			{
				return true;
			}
		}

		return false;
	}

	private function failure(string $code, ?array $customData = null): Result
	{
		return (new Result())->addError(new Error($code, $code, $customData));
	}
}
