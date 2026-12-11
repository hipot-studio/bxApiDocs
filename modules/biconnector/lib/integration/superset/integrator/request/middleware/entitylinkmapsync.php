<?php

namespace Bitrix\BIConnector\Integration\Superset\Integrator\Request\Middleware;

use Bitrix\BIConnector\Integration\Superset\Integrator\IntegratorFactory;
use Bitrix\BIConnector\Integration\Superset\Integrator\Request\IntegratorRequest;
use Bitrix\BIConnector\Integration\Superset\Integrator\Request\IntegratorResponse;
use Bitrix\BIConnector\Integration\Superset\SupersetInitializer;
use Bitrix\BIConnector\Internal\Services\EntityLink\EntityLinkMapBuilder;
use Bitrix\BIConnector\Superset\Logger\Logger;
use Bitrix\Main\Application;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Error;
use Bitrix\Main\Web\Json;

/**
 * Sends the entity links map to Superset at most once an hour: when the map has changed, and once a day anyway.
 *
 * The request it rides on never waits for it: the map is built and sent by a background job, and a failure
 * there is logged here only, and not at all when the map has no receiver yet. The hash is stored after
 * a successful send only, so a failed send is repeated in an hour.
 * The daily send restores a map that Superset lost without the portal knowing, as on a reinstall at the same address.
 */
final class EntityLinkMapSync extends Base
{
	public const ID = 'ENTITY_LINK_MAP_SYNC';
	public const HASH_OPTION = '~superset_entity_links_hash';
	public const TIME_OPTION = '~superset_entity_links_last_attempt';
	public const SENT_TIME_OPTION = '~superset_entity_links_sent_at';
	public const INTERVAL = 3600;
	public const HASH_TTL = 86400;
	// Superset of the self-hosted box is older than the build that keeps the map.
	private const ERROR_VERSION_NOT_SUPPORTED = 'VERSION_NOT_SUPPORTED';

	/** @var \Closure(): array */
	private readonly \Closure $mapBuilder;
	/** @var \Closure(string): IntegratorResponse */
	private readonly \Closure $sender;
	/** @var \Closure(\Closure): void */
	private readonly \Closure $scheduler;

	/**
	 * @param \Closure|null $mapBuilder Returns the map to send.
	 * @param \Closure|null $sender Takes the map as JSON and sends it, returns the response of the integrator.
	 * @param \Closure|null $scheduler Takes the job of building and sending and runs it later.
	 */
	public function __construct(?\Closure $mapBuilder = null, ?\Closure $sender = null, ?\Closure $scheduler = null)
	{
		$this->mapBuilder = $mapBuilder ?? static fn(): array => (new EntityLinkMapBuilder())->build();
		$this->sender = $sender
			?? static function (string $mapJson): IntegratorResponse {
				return IntegratorFactory::getInstance()->setEntityLinks($mapJson);
			}
		;
		$this->scheduler = $scheduler
			?? static function (\Closure $job): void {
				Application::getInstance()->addBackgroundJob($job);
			}
		;
	}

	public static function getMiddlewareId(): string
	{
		return self::ID;
	}

	/**
	 * Makes the next hit send the map again: the Superset it goes to may not have it.
	 */
	public static function resetSentMap(): void
	{
		Option::delete('biconnector', ['name' => self::HASH_OPTION]);
		Option::delete('biconnector', ['name' => self::TIME_OPTION]);
		Option::delete('biconnector', ['name' => self::SENT_TIME_OPTION]);
	}

	public function beforeRequest(IntegratorRequest $request): ?IntegratorResponse
	{
		if (!SupersetInitializer::isSupersetReady())
		{
			return null;
		}

		$now = time();
		$lastAttempt = (int)Option::get('biconnector', self::TIME_OPTION, 0);
		if ($now - $lastAttempt < self::INTERVAL)
		{
			return null;
		}

		Option::set('biconnector', self::TIME_OPTION, $now);
		($this->scheduler)(fn() => $this->sync());

		return null;
	}

	private function sync(): void
	{
		try
		{
			$map = ($this->mapBuilder)();
			$hash = EntityLinkMapBuilder::hash($map);
			if ($hash === (string)Option::get('biconnector', self::HASH_OPTION, '') && !$this->isSentMapExpired())
			{
				return;
			}

			$response = ($this->sender)(Json::encode($map));
			if (self::isReceiverMissing($response))
			{
				// Tried again in an hour, with nothing logged: the receiver appears once the box is updated.
				return;
			}

			if ($response->hasErrors() || $response->getStatus() >= 300)
			{
				// The only record of the failure: the integrators send the map without their request logger.
				$errors = $response->getErrors()
					?: [new Error('Entity links map is not accepted, status ' . $response->getStatus())]
				;
				Logger::logErrors($errors, ['action' => 'entityLinks/set', 'status' => (string)$response->getStatus()]);

				return;
			}

			Option::set('biconnector', self::HASH_OPTION, $hash);
			Option::set('biconnector', self::SENT_TIME_OPTION, time());
		}
		catch (\Throwable $exception)
		{
			Logger::logErrors([new Error($exception->getMessage())], ['action' => 'entityLinks/set']);
		}
	}

	private function isSentMapExpired(): bool
	{
		$sentAt = (int)Option::get('biconnector', self::SENT_TIME_OPTION, 0);

		return time() - $sentAt >= self::HASH_TTL;
	}

	/**
	 * Nobody to keep the map yet: a box with an older superset module, a Superset without the route
	 * of the map, a self-hosted Superset below the build that keeps it.
	 */
	private static function isReceiverMissing(IntegratorResponse $response): bool
	{
		if ($response->getStatus() === IntegratorResponse::STATUS_NOT_FOUND)
		{
			return true;
		}

		foreach ($response->getErrors() as $error)
		{
			if ($error->getCode() === self::ERROR_VERSION_NOT_SUPPORTED)
			{
				return true;
			}
		}

		return false;
	}
}
