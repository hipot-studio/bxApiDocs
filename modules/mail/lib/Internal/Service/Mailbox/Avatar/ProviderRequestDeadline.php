<?php

declare(strict_types=1);

namespace Bitrix\Mail\Internal\Service\Mailbox\Avatar;

use Bitrix\Main\Web\Http\Response;
use Bitrix\Main\Web\Http\ResponseBuilder;
use Bitrix\Main\Web\Http\Stream;
use Bitrix\Main\Web\HttpClient;

/**
 * The moment every request of one check of the portrait has to end by, whatever the request is for: the renewal
 * of the token, the profile or the download. A request is made only while what is left holds one, and under
 * limits that fit what is left.
 *
 * The connection and the wait for the answer split what is left, so the two limits together never exceed it.
 * The client restarts the wait after every piece that arrives, so the body of the answer also watches its
 * pieces: once another wait could end past the deadline, the next piece is refused and the client breaks the
 * reading. The client offers no such watch before the headers are whole (Http\Socket\Handler::receiveHeaders()):
 * there a provider sending its headers slowly is held only by the limits of the client.
 */
final class ProviderRequestDeadline
{
	/** Seconds a request needs at least: the client counts whole seconds, one for the connection, one for a read. */
	public const MIN_REQUEST_SECONDS = 2;

	/**
	 * Seconds the clock may move between setting a deadline and bounding the first request by it: a budget of
	 * ten seconds set a moment ago still gives ten whole seconds, not nine.
	 */
	private const CLOCK_TOLERANCE = 0.001;

	private \Closure $clock;

	/**
	 * @param float $at the moment, on $clock, the requests have to end by
	 * @param \Closure|null $clock fn(): float|int — time in seconds; monotonic by default
	 */
	public function __construct(private readonly float $at, ?\Closure $clock = null)
	{
		$this->clock = $clock ?? static fn(): float => hrtime(true) / 1e9;
	}

	/** The deadline $seconds from now. */
	public static function in(float $seconds, ?\Closure $clock = null): self
	{
		$clock ??= static fn(): float => hrtime(true) / 1e9;

		return new self((float)$clock() + $seconds, $clock);
	}

	public function secondsLeft(): float
	{
		return $this->at - (float)($this->clock)();
	}

	/** Whether what is left still holds a request; a spent deadline sends none. */
	public function holdsRequest(): bool
	{
		return $this->secondsLeft() + self::CLOCK_TOLERANCE >= self::MIN_REQUEST_SECONDS;
	}

	/**
	 * A client bounded by what is left: neither limit is longer than the one given, the two together fit what is
	 * left, and neither the body after late headers nor a piece after which another wait could end past the
	 * deadline is read. A caller that sets its own fetch callback keeps the check of $isLate in it.
	 *
	 * @param \Closure $createClient fn(): HttpClient — called only when a request still fits
	 * @return array{0: HttpClient, 1: \Closure}|null the client and fn(): bool — true once another wait of the
	 * client could end past the deadline; null when what is left holds no request, and then no client is made
	 */
	public function bound(\Closure $createClient, int $timeout, int $streamTimeout): ?array
	{
		$startedAt = (float)($this->clock)();
		$left = (int)floor($this->at - $startedAt + self::CLOCK_TOLERANCE);
		if ($left < self::MIN_REQUEST_SECONDS)
		{
			return null;
		}

		$timeout = max(1, min($timeout, intdiv($left, 2)));
		$streamTimeout = max(1, min($streamTimeout, $left - $timeout));

		// A wait started after this moment could end past the deadline.
		$lastWaitAt = $startedAt + $left - $streamTimeout;
		$isLate = fn(): bool => (float)($this->clock)() > $lastWaitAt;

		/** @var HttpClient $client */
		$client = $createClient();
		$client->setTimeout($timeout);
		$client->setStreamTimeout($streamTimeout);
		$client->setResponseBuilder(self::createResponseBuilder($isLate));
		// Headers that came after the last wait could fit leave the body unread.
		$client->shouldFetchBody(static fn(): bool => !$isLate());

		return [$client, $isLate];
	}

	/**
	 * The body of the answer refuses a piece that arrived late; the client then breaks the reading.
	 * The body is wrapped after the builder of the client has set it up, so the unchunking and
	 * unpacking filters of the stream stay in place.
	 */
	private static function createResponseBuilder(\Closure $isLate): ResponseBuilder
	{
		return new class($isLate) extends ResponseBuilder {
			public function __construct(private readonly \Closure $isLate)
			{
			}

			public function createFromString(string $response): Response
			{
				$built = parent::createFromString($response);
				$body = new class($built->getBody(), $this->isLate) extends Stream {
					public function __construct(Stream $body, private readonly \Closure $isLate)
					{
						parent::__construct($body);
					}

					public function write(string $string): int
					{
						if (($this->isLate)())
						{
							throw new \RuntimeException('The deadline of the request has passed.');
						}

						return parent::write($string);
					}
				};

				/** @var Response $wrapped */
				$wrapped = $built->withBody($body);

				return $wrapped;
			}
		};
	}
}
