<?php

namespace Bitrix\Sign\Item\Api\Document\FilledFile;

use Bitrix\Main;
use Bitrix\Sign\Item;

/**
 * Answer of a filled file build: either the content of the built file, or the outcome telling the
 * caller what to do with the failure. Content is set on `BuildOutcome::SUCCESS` only, and every
 * other outcome carries at least one error, so `isSuccess()` stays the single guard before the
 * content is read.
 */
final class BuildResponse extends Item\Api\Response
{
	private function __construct(
		public readonly BuildOutcome $outcome,
		public readonly ?Item\Fs\FileContent $content = null,
	)
	{}

	public static function createSuccess(Item\Fs\FileContent $content): self
	{
		return new self(BuildOutcome::SUCCESS, $content);
	}

	/**
	 * @param Main\Error[] $errors
	 */
	public static function createFailure(BuildOutcome $outcome, array $errors): self
	{
		$response = new self($outcome);
		$response->addErrors($errors);

		return $response;
	}

	public function isRetryable(): bool
	{
		return $this->outcome === BuildOutcome::RETRYABLE_FAILURE;
	}

	public function isTerminal(): bool
	{
		return $this->outcome === BuildOutcome::TERMINAL_FAILURE;
	}

	public function isRouteMissing(): bool
	{
		return $this->outcome === BuildOutcome::ROUTE_MISSING;
	}
}
