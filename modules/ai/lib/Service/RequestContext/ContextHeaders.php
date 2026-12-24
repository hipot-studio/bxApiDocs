<?php

declare(strict_types=1);

namespace Bitrix\AI\Service\RequestContext;

use Bitrix\AI\Public\Service\PortalMemberId;
use Bitrix\Main\Application;
use Bitrix\Main\Config\Option;
use Bitrix\Main\DB\Connection;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Diag;
use Bitrix\Main\Engine\UrlManager;
use Bitrix\Main\Web\HttpClient;
use Bitrix\Main\Web\JWT;

/**
 * Attribution context for an outbound AI request: who asks, from which portal, at which
 * service class — signed once and attached to the HTTP client as headers.
 *
 * A decorator over a ready client, like {@see \Bitrix\AI\Service\BasicAuthToken}: it never
 * touches the request body and never throws, because a request that cannot carry context
 * must still go out. The computed service class is returned so that a send point can put
 * the number into its body without computing the class a second time.
 *
 * Nobody verifies the signature yet — that is a separate, deliberately deferred task.
 */
final class ContextHeaders
{
	public const HEADER_SIGNED_CONTEXT = 'X-Signed-Context';
	public const HEADER_FEATURE = 'X-Cuet-Feature';

	public const OPTION_SECRET = 'cuet_context_secret';

	private const AUDIENCE = 'cuet';
	private const TOKEN_TTL = 3600;
	private const LOGGER_ID = 'ai.RequestContext';

	private const SECRET_INIT_LOCK = 'ai_cuet_context_secret_init';

	/** Short on purpose: an outbound request waits for it, and losing the lock only skips the context. */
	private const SECRET_INIT_LOCK_TIMEOUT = 5;

	/** Receiver's own cap on the header value; a longer token is dropped, not truncated. */
	private const MAX_TOKEN_BYTES = 1024;

	public const FEATURE_MAX_LENGTH = 64;

	/**
	 * Pause after a failed initialization before the next attempt under the lock. Long enough to spare
	 * the outbound requests of a hit the wait on the lock, short enough for a long-lived process.
	 */
	private const SECRET_INIT_RETRY_SECONDS = 60;

	/**
	 * Secret found past the option by this process: null until one was found. Only a found secret is
	 * remembered — a failure must not leave a long-lived process without context until its end.
	 */
	private static ?string $initOutcome = null;

	/**
	 * Time of the last failed initialization of this process, null when there was none. Within the
	 * pause a request only rereads the table: a concurrent winner may have written the secret.
	 */
	private static ?int $initFailedAt = null;

	/**
	 * Attaches the context headers to a client and reports the service class of the call.
	 *
	 * @param HttpClient $httpClient Client the request is about to be sent with.
	 * @param CallType $callType Kind of the call — the only input the service class is derived from.
	 * @param string $feature Product label, travels as an ordinary header and never inside the token.
	 * @param int|null $userId Portal user behind the request; null for calls without one.
	 * @return ServiceClass Service class of the call, the built-in one when it could not be computed.
	 *         Send points whose body carries no `priority` field may ignore it.
	 */
	public static function applyTo(
		HttpClient $httpClient,
		CallType $callType,
		string $feature,
		?int $userId = null,
		?BizprocContext $bizprocContext = null,
	): ServiceClass
	{
		try
		{
			return self::attachTo($httpClient, $callType, $feature, $userId, $bizprocContext);
		}
		catch (\Throwable $exception)
		{
			// The context is information about the request, not a condition of it: whatever
			// fails on the way to the headers, the request itself must still go out. The
			// built-in class is returned so that the send point stays on the single
			// computation even when nothing could be read.
			self::log('error', 'context skipped: unexpected failure', ['type' => $exception::class]);

			return ServiceClass::builtInFor($callType);
		}
	}

	private static function attachTo(
		HttpClient $httpClient,
		CallType $callType,
		string $feature,
		?int $userId,
		?BizprocContext $bizprocContext,
	): ServiceClass
	{
		// Order here is part of the contract, not layout: the label follows from the arguments
		// alone, so it is set before anything reaches for external state. Whatever the option,
		// the secret or the signing then runs into, it cannot take the label down with it.
		if (self::isWellFormedFeature($feature))
		{
			$httpClient->setHeader(self::HEADER_FEATURE, $feature);
		}
		else
		{
			self::log('warning', 'feature dropped: bad shape', ['feature' => $feature]);
		}

		$serviceClass = ServiceClass::forCallType($callType);

		$secret = self::getSecret();
		if ($secret === '')
		{
			self::log('notice', 'context skipped: no secret');

			return $serviceClass;
		}

		$token = self::issueToken($secret, $serviceClass, $userId, $bizprocContext);
		if ($token === null)
		{
			return $serviceClass;
		}

		if (strlen($token) > self::MAX_TOKEN_BYTES)
		{
			self::log('error', 'context skipped: token too long', ['length' => strlen($token)]);

			return $serviceClass;
		}

		$httpClient->setHeader(self::HEADER_SIGNED_CONTEXT, $token);
		self::log('debug', 'context sent', [
			'feature' => $feature,
			'class' => $serviceClass->claim,
			'callType' => $callType->value,
		]);

		return $serviceClass;
	}

	private static function issueToken(
		string $secret,
		ServiceClass $serviceClass,
		?int $userId,
		?BizprocContext $bizprocContext,
	): ?string
	{
		$issuedAt = time();
		$claims = [
			'iss' => self::getMemberId(),
			'aud' => self::AUDIENCE,
			'sub' => $userId === null || $userId <= 0 ? '' : (string)$userId,
			'iat' => $issuedAt,
			'exp' => $issuedAt + self::TOKEN_TTL,
			'portalDomain' => self::getPortalDomain(),
			'priority' => $serviceClass->claim,
		];
		if ($bizprocContext !== null)
		{
			$claims['bp'] = (object)$bizprocContext->toArray();
		}

		try
		{
			$token = JWT::encode($claims, $secret, 'HS256');
			if ($bizprocContext !== null)
			{
				foreach (['nodeId', 'templateId'] as $field)
				{
					if (strlen($token) <= self::MAX_TOKEN_BYTES)
					{
						return $token;
					}

					unset($claims['bp']->{$field});
					$token = JWT::encode($claims, $secret, 'HS256');
				}

				if (strlen($token) > self::MAX_TOKEN_BYTES)
				{
					if ($bizprocContext->isCompanyQuota())
					{
						self::log('warning', 'BP billing context too long');

						return null;
					}

					unset($claims['bp']);
					self::log('warning', 'BP context dropped: token too long');
					$token = JWT::encode($claims, $secret, 'HS256');
				}
			}

			return $token;
		}
		catch (\Throwable $exception)
		{
			// The secret must not reach the log, so only the class of failure is reported.
			self::log('error', 'context skipped: signing failed', ['type' => $exception::class]);

			return null;
		}
	}

	/**
	 * The signing secret, generated on first use when the update has not seeded it yet.
	 *
	 * Empty is a legitimate answer here, not a failure: the caller drops the token and sends the
	 * request without context. That is why nothing on this path is allowed to escape - a portal
	 * whose secret cannot be created must still reach the service.
	 */
	private static function getSecret(): string
	{
		$secret = Option::get('ai', self::OPTION_SECRET, '');
		$secret = is_string($secret) ? $secret : '';
		if ($secret !== '')
		{
			return $secret;
		}

		if (self::$initOutcome !== null)
		{
			return self::$initOutcome;
		}

		if (self::$initFailedAt !== null)
		{
			$secret = self::rereadSecretAfterFailure();
			if ($secret !== '')
			{
				return self::rememberSecret($secret);
			}

			if (time() - self::$initFailedAt < self::SECRET_INIT_RETRY_SECONDS)
			{
				return '';
			}
		}

		try
		{
			$secret = self::initSecret();
		}
		catch (\Throwable $exception)
		{
			$secret = '';

			// The secret must not reach the log, so only the class of failure is reported.
			self::log('error', 'secret init failed', ['type' => $exception::class]);
		}

		if ($secret === '')
		{
			self::$initFailedAt = time();

			return '';
		}

		return self::rememberSecret($secret);
	}

	private static function rememberSecret(string $secret): string
	{
		self::$initOutcome = $secret;
		self::$initFailedAt = null;

		return $secret;
	}

	/**
	 * A single cheap query without the lock. Its failure is not logged: the attempt under the lock that
	 * follows the pause reports a broken database anyway, and here it would repeat on every request.
	 */
	private static function rereadSecretAfterFailure(): string
	{
		try
		{
			return self::readSecretUncached(Application::getInstance()->getConnection());
		}
		catch (\Throwable)
		{
			return '';
		}
	}

	/**
	 * Runtime fallback for a portal the updater has not reached. Authoritatively the option is
	 * seeded by the update, in a single-threaded context; here the generation is serialized with a
	 * named lock so two concurrent first requests do not write two different secrets, which the
	 * receiver would later see as a portal that signs with a key it did not register.
	 */
	private static function initSecret(): string
	{
		$connection = Application::getInstance()->getConnection();

		// Cache-BYPASSING read: Option::get() caches the module's options in a per-request static after
		// the first load, so a process that read an empty value BEFORE the winner's Option::set would
		// still see empty. Standing in front of the lock, it also keeps a request that has simply lost
		// the race off the lock queue: the answer is already in the table.
		$secret = self::readSecretUncached($connection);
		if ($secret !== '')
		{
			return $secret;
		}

		if (!$connection->lock(self::SECRET_INIT_LOCK, self::SECRET_INIT_LOCK_TIMEOUT))
		{
			// Without the lock held there is no way to be the only generator, and a losing write would
			// replace a secret other requests are already signing with. Skipping the context of this
			// one request costs nothing: the next one, past the lock, gets the secret the winner wrote.
			self::log('notice', 'secret init skipped: lock not acquired');

			return '';
		}

		try
		{
			// The read is repeated under the lock, and only this one closes the race: the winner may
			// have written between the read above and the moment the lock was granted.
			$secret = self::readSecretUncached($connection);
			if ($secret !== '')
			{
				return $secret;
			}

			$secret = bin2hex(random_bytes(32));
			Option::set('ai', self::OPTION_SECRET, $secret);

			return $secret;
		}
		finally
		{
			$connection->unlock(self::SECRET_INIT_LOCK);
		}
	}

	/**
	 * Reads the secret straight from b_option, past the per-request static of Option, so that a late
	 * generator observes a secret a concurrent process has just persisted. The option is written
	 * globally (Option::set with no site), and b_option holds exactly the global rows.
	 *
	 * Master-only, like Option::load: with the cluster module a plain SELECT is served by a replica,
	 * and a lagging one would answer "empty" to a portal whose secret is already being signed with.
	 */
	private static function readSecretUncached(Connection $connection): string
	{
		$sqlHelper = $connection->getSqlHelper();

		$sql = 'SELECT ' . $sqlHelper->quote('VALUE') . ' FROM ' . $sqlHelper->quote('b_option')
			. ' WHERE ' . $sqlHelper->quote('MODULE_ID') . " = 'ai'"
			. ' AND ' . $sqlHelper->quote('NAME') . " = '" . $sqlHelper->forSql(self::OPTION_SECRET) . "'"
		;

		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			$row = $connection->query($sql, 1)->fetch();
		}
		finally
		{
			$pool->useMasterOnly(false);
		}

		return is_array($row) && isset($row['VALUE']) ? (string)$row['VALUE'] : '';
	}

	/**
	 * Portal identity in the outside world. Empty in a boxed install while the BoxPortalMemberId
	 * flag is off — the portal domain stays the only carrier of identity there.
	 */
	private static function getMemberId(): string
	{
		try
		{
			return ServiceLocator::getInstance()->get(PortalMemberId::class)->get();
		}
		catch (\Throwable $exception)
		{
			// The identity is one claim of the token, not a condition of it: the token goes out with
			// an empty issuer, as it does on a portal that has no member id at all.
			self::log('error', 'member id skipped: unexpected failure', ['type' => $exception::class]);

			return '';
		}
	}

	/**
	 * Bare portal host: no scheme, no port, no path. Empty when the source gives no host.
	 */
	private static function getPortalDomain(): string
	{
		$host = parse_url(UrlManager::getInstance()->getHostUrl(), PHP_URL_HOST);

		return is_string($host) ? $host : '';
	}

	/**
	 * Anchored with `D` on purpose: without it `$` also matches in front of a trailing line
	 * break, and a break inside a header value is how a second header gets forged.
	 */
	private static function isWellFormedFeature(string $feature): bool
	{
		return preg_match('/^[A-Za-z0-9._-]{1,' . self::FEATURE_MAX_LENGTH . '}$/D', $feature) === 1;
	}

	/**
	 * @internal Shared by the request-context classes so that every fact about the context
	 *           lands in one logger.
	 */
	public static function log(string $level, string $message, array $context = []): void
	{
		if ($context !== [])
		{
			// Rendered into the message rather than passed as context: the formatter only
			// substitutes {placeholders}, so context keys would otherwise never be seen.
			$pairs = [];
			foreach ($context as $key => $value)
			{
				// Values reach the log from the request itself — a feature label is a module id
				// the caller passed in. A line break inside one would forge a second log record,
				// so control characters are escaped rather than written through.
				$rendered = is_scalar($value) ? (string)$value : gettype($value);
				$pairs[] = $key . '=' . addcslashes($rendered, "\x00..\x1F\x7F");
			}

			$message .= ' [' . implode(', ', $pairs) . ']';
		}

		try
		{
			Diag\Logger::create(self::LOGGER_ID)?->log($level, $message);
		}
		catch (\Throwable)
		{
			// A log line is never worth the request it reports on.
		}
	}
}
