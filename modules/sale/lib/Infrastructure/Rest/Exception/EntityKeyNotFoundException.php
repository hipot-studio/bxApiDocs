<?php

declare(strict_types=1);

namespace Bitrix\Sale\Infrastructure\Rest\Exception;

use Bitrix\Rest\V3\Exception\EntityNotFoundException;

/**
 * "Not found" for a record keyed by a string: a status, a language row of a status.
 *
 * The platform exception takes a number only, and a string key cast to it would name `0` instead
 * of what the client asked for. The code, the status and the phrase stay those of the platform, so
 * a client tells the refusal apart the same way it does for a numeric identifier.
 */
final class EntityKeyNotFoundException extends EntityNotFoundException
{
	private readonly string $key;

	public function __construct(string $key)
	{
		// The parent constructor builds the message, so the key has to be in place before it runs.
		$this->key = $key;

		parent::__construct(0);
	}

	protected function getClassWithPhrase(): string
	{
		return EntityNotFoundException::class;
	}

	protected function getMessagePhraseReplacement(): ?array
	{
		return [
			'#ID#' => $this->key,
		];
	}
}
