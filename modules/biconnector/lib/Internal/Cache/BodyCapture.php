<?php
namespace Bitrix\BIConnector\Internal\Cache;

/**
 * Collects a copy of the streamed response body for the cache, up to a byte cap. Past the cap the copy
 * is dropped while the caller keeps streaming, so a large export keeps peak memory bounded by the cap
 * instead of the full response. It is fed explicitly by the printer rather than installed as an output
 * buffer handler: a handler would turn any fatal error raised while it runs into
 * "Cannot use output buffering in output buffering display handlers" and hide the original error.
 */
final class BodyCapture
{
	private string $body = '';
	private bool $capturing = true;

	public function __construct(private readonly int $maxBytes)
	{
	}

	public function append(string $chunk): void
	{
		if ($this->capturing)
		{
			if (strlen($this->body) + strlen($chunk) > $this->maxBytes)
			{
				$this->capturing = false;
				$this->body = '';
			}
			else
			{
				$this->body .= $chunk;
			}
		}
	}

	public function isComplete(): bool
	{
		return $this->capturing;
	}

	public function getBody(): string
	{
		return $this->body;
	}
}
