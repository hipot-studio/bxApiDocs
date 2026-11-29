<?php

declare(strict_types=1);

namespace Bitrix\Sign\Rest\V3\Exception;

use Bitrix\Rest\V3\Exception\RestException;

/**
 * A refusal of the sign REST v3 contract.
 *
 * The typed catalog preserves public codes, phrases and the logging policy independently of the class.
 */
abstract class SignRestException extends RestException
{
	/** @var list<array{field: string, code: string}> */
	private readonly array $validation;

	/**
	 * @param list<array{field: string, code: string}> $validation fields refused together with $field
	 */
	protected function __construct(
		private readonly ErrorCode $error,
		private readonly ?string $field = null,
		array $validation = [],
		private readonly array $messageReplacement = [],
		?\Throwable $previous = null,
	)
	{
		$this->validation = self::normalizeValidation($validation);

		parent::__construct($previous, $error->getStatus());
	}

	/**
	 * @param list<array{field: string, code: string}> $validation
	 * @param array<string, string> $messageReplacement
	 */
	public static function fromCode(
		ErrorCode $error,
		?string $field = null,
		array $validation = [],
		array $messageReplacement = [],
		?\Throwable $previous = null,
	): self
	{
		$field ??= $error->getField();

		return $error->isLogged()
			? new LoggedRestException($error, $field, $validation, $messageReplacement, $previous)
			: new ExpectedRestException($error, $field, $validation, $messageReplacement, $previous);
	}

	public function getRegistryCode(): string
	{
		return $this->error->value;
	}

	public function output(?string $responseLanguage = null): array
	{
		$out = parent::output($responseLanguage);

		$validation = $this->validation;
		if ($this->field !== null)
		{
			array_unshift($validation, ['field' => $this->field, 'code' => $this->getRegistryCode()]);
		}

		if ($validation !== [])
		{
			$out['validation'] = $validation;
		}

		return $out;
	}

	protected function getMessagePhraseCode(): string
	{
		return $this->error->getPhraseCode();
	}

	protected function getClassWithPhrase(): string
	{
		return self::class;
	}

	protected function getMessagePhraseReplacement(): ?array
	{
		return $this->messageReplacement;
	}

	/**
	 * @return list<array{field: string, code: string}>
	 */
	private static function normalizeValidation(array $validation): array
	{
		$items = [];
		foreach ($validation as $item)
		{
			if (!is_array($item) || !is_string($item['field'] ?? null) || !is_string($item['code'] ?? null))
			{
				throw new \InvalidArgumentException('A validation item must carry a string field and a string code');
			}

			$items[] = ['field' => $item['field'], 'code' => $item['code']];
		}

		return $items;
	}
}
