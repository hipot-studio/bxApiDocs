<?php

declare(strict_types=1);

namespace Bitrix\Mail\Internal\Service\Mailbox\Avatar;

use Bitrix\Mail\Internal\Service\Avatar\AvatarImageProcessor;
use Bitrix\Main\Application;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Main\Web\Http\Response;
use Bitrix\Main\Web\HttpClient;

/**
 * Bytes of the portrait, taken by the portal itself from the address of the provider. Redirects are
 * walked by hand and not by the client: an answer names the next address, and that address is asked
 * about the same way the first one was, so a hop cannot lead the portal off the hosts of the provider.
 * The whole walk shares one budget of time, and no more than the deadline of the check leaves: a hop is
 * asked only within what the earlier ones left, under the limits of ProviderRequestDeadline::bound().
 */
final class ProviderAvatarDownloader
{
	public const TIMEOUT = 5;
	public const STREAM_TIMEOUT = 5;

	/** Redirects walked after the first request; a fourth one ends the walk without an answer. */
	public const MAX_HOPS = 3;

	/**
	 * Seconds for the whole walk, hops included: the limits of one request with nothing spent yet
	 * (connection plus waiting for the answer), so redirects never make the save of the mailbox wait
	 * longer than one slow answer.
	 */
	public const TIME_BUDGET = self::TIMEOUT + self::STREAM_TIMEOUT;

	private \Closure $clientFactory;
	private \Closure $clock;

	/**
	 * @param \Closure|null $clock fn(): float — monotonic time in seconds
	 */
	public function __construct(?\Closure $clientFactory = null, ?\Closure $clock = null)
	{
		$this->clientFactory = $clientFactory ?? static fn(): HttpClient => new HttpClient();
		$this->clock = $clock ?? static fn(): float => hrtime(true) / 1e9;
	}

	/**
	 * @param ProviderRequestDeadline|null $deadline the deadline of the check; the walk keeps its own budget within it
	 * @return Result data: array{file: array{name: string, type: string, content: string}, url: string}
	 */
	public function download(string $service, string $url, ?ProviderRequestDeadline $deadline = null): Result
	{
		try
		{
			$budget = null;

			for ($hop = 0; $hop <= self::MAX_HOPS; $hop++)
			{
				if (!ProviderAvatarLocator::isAllowedUrl($service, $url))
				{
					return $this->failure(ProviderAvatarLocator::ERROR_URL_REJECTED);
				}

				$budget ??= ProviderRequestDeadline::in(
					min((float)self::TIME_BUDGET, $deadline?->secondsLeft() ?? (float)self::TIME_BUDGET),
					$this->clock,
				);
				$bounded = $budget->bound($this->clientFactory, self::TIMEOUT, self::STREAM_TIMEOUT);
				if ($bounded === null)
				{
					return $this->failure(ProviderAvatarLocator::ERROR_UNAVAILABLE);
				}
				[$client, $isLate] = $bounded;
				$this->limitClient($client, $isLate);

				$body = $client->get($url);
				$status = (int)$client->getStatus();

				if ($status >= 300 && $status < 400)
				{
					$location = $client->getHeaders()->get('Location');
					if (!is_string($location) || $location === '')
					{
						return $this->failure(ProviderAvatarLocator::ERROR_UNAVAILABLE);
					}
					$url = $location;

					continue;
				}

				if (!is_string($body) || $status !== 200)
				{
					return $this->failure(ProviderAvatarLocator::ERROR_UNAVAILABLE);
				}

				// The client breaks the read at the same limit; the check answers the body that arrived whole.
				if ($body === '' || strlen($body) > AvatarImageProcessor::MAX_FILE_SIZE)
				{
					return $this->failure(ProviderAvatarLocator::ERROR_UNAVAILABLE);
				}

				return (new Result())->setData([
					'file' => [
						'name' => 'avatar',
						'type' => (string)$client->getHeaders()->getContentType(),
						'content' => $body,
					],
					'url' => $url,
				]);
			}

			return $this->failure(ProviderAvatarLocator::ERROR_UNAVAILABLE);
		}
		catch (\Throwable $exception)
		{
			Application::getInstance()->getExceptionHandler()->writeToLog($exception);

			return $this->failure(ProviderAvatarLocator::ERROR_UNAVAILABLE);
		}
	}

	/**
	 * Every request of the walk is made under these limits, whatever the factory handed over; the timeouts
	 * have been set by the budget of the walk.
	 *
	 * @param \Closure $isLate fn(): bool — true once another wait of the client could end past the budget
	 */
	private function limitClient(HttpClient $client, \Closure $isLate): void
	{
		$client->setPrivateIp(false);
		$client->setRedirect(false);
		$client->setBodyLengthMax(AvatarImageProcessor::MAX_FILE_SIZE);
		// Only a portrait needs its body: a hop is read from the headers, and so is a refusal.
		$client->shouldFetchBody(
			static fn(Response $response): bool => $response->getStatusCode() === 200 && !$isLate(),
		);
	}

	private function failure(string $code): Result
	{
		return (new Result())->addError(new Error($code, $code));
	}
}
