<?php

namespace Bitrix\Location\Routing\Transport;

use Bitrix\Main\Web\Http\NetworkException;
use Bitrix\Main\Web\Http\Socket\Stream;
use Psr\Http\Message\RequestInterface;

/** @internal */
final class RoutingSocketStream extends Stream
{
	public function __construct(
		Stream $socket,
		private readonly RequestInterface $request,
		private readonly float $deadline,
	)
	{
		parent::__construct($socket->getAddress(), [
			'socketTimeout' => $socket->socketTimeout,
			'streamTimeout' => $socket->streamTimeout,
			'contextOptions' => $socket->contextOptions,
			'async' => true,
		]);
	}

	public function connect(): void
	{
		parent::connect();
		$this->waitForSocket(true, $this->socketTimeout);
		if (stream_socket_get_name($this->resource, true) === false)
		{
			throw new NetworkException($this->request, 'Unable to connect to routing server.');
		}
	}

	public function gets()
	{
		$line = '';
		do
		{
			$this->remaining();
			$part = parent::gets();
			if ($part !== false)
			{
				$line .= $part;
				if (str_ends_with($part, "\n"))
				{
					return $line;
				}
			}
			if ($this->eof())
			{
				return $line === '' ? false : $line;
			}
			$this->waitForSocket(false, $this->streamTimeout);
		}
		while (true);
	}

	public function read(int $length): string
	{
		do
		{
			$this->remaining();
			$part = parent::read($length);
			if ($part !== '' || $this->eof())
			{
				return $part;
			}
			$this->waitForSocket(false, $this->streamTimeout);
		}
		while (true);
	}

	public function write(string $string): int
	{
		$length = strlen($string);
		$sent = 0;
		while ($sent < $length)
		{
			$this->waitForSocket(true, $this->streamTimeout);
			$sent += parent::write(substr($string, $sent));
		}

		return $sent;
	}

	public function enableCrypto(bool $enable = true)
	{
		while (($result = parent::enableCrypto($enable)) === 0)
		{
			// OpenSSL may need another write as well as incoming handshake data.
			$this->waitForSocket(false, 0.05, true);
		}

		return $result;
	}

	private function waitForSocket(bool $writing, float $timeout, bool $retry = false): void
	{
		$remaining = min($timeout, $this->remaining());
		$read = $writing ? null : [$this->resource];
		$write = $writing ? [$this->resource] : null;
		$except = null;
		$seconds = (int)$remaining;
		$microseconds = (int)(($remaining - $seconds) * 1e6);
		$ready = stream_select($read, $write, $except, $seconds, $microseconds);
		if ($ready === false)
		{
			throw new NetworkException($this->request, 'Unable to wait for routing socket.');
		}
		if ($ready === 0 && !$retry)
		{
			throw new NetworkException($this->request, 'Routing request timed out.');
		}
	}

	private function remaining(): float
	{
		$remaining = $this->deadline - hrtime(true) / 1e9;
		if ($remaining <= 0)
		{
			throw new NetworkException($this->request, 'Routing request timed out.');
		}

		return $remaining;
	}
}
