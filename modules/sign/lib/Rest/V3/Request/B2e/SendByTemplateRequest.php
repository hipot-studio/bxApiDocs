<?php

declare(strict_types=1);

namespace Bitrix\Sign\Rest\V3\Request\B2e;

use Bitrix\Main\Error;
use Bitrix\Main\HttpRequest;
use Bitrix\Main\Validation\Rule\NotEmpty;
use Bitrix\Main\Validation\Rule\PositiveNumber;
use Bitrix\Main\Validation\ValidationError;
use Bitrix\Main\Validation\ValidationResult;
use Bitrix\Main\Validation\Validator\LengthValidator;
use Bitrix\Main\Validation\Validator\MinValidator;
use Bitrix\Main\Validation\Validator\NotEmptyValidator;
use Bitrix\Rest\V3\Exception\Validation\RequestValidationException;
use Bitrix\Sign\Rest\V3\Request\SignRestRequest;

/**
 * Input of sign.b2e.template.send.
 *
 * Values the property rules of the core cannot express are checked after it: an optional identifier
 * (#[PositiveNumber] would refuse its null default as "not a number") and the keys of externalSettings.
 */
final class SendByTemplateRequest extends SignRestRequest
{
	private const EXTERNAL_ID_MAX_LENGTH = 255;

	#[NotEmpty]
	public string $templateUid;

	#[PositiveNumber]
	public int $signerUserId;

	public ?int $responsibleUserId = null;

	/**
	 * @var array{externalId?: string, externalDateCreate?: string}|null
	 */
	public ?array $externalSettings = null;

	public static function create(HttpRequest $httpRequest, string $dtoClass, array $options = []): static
	{
		$request = parent::create($httpRequest, $dtoClass, $options);

		$errors = [...$request->checkResponsibleUserId(), ...$request->checkExternalSettings()];
		if ($errors !== [])
		{
			throw new RequestValidationException($errors);
		}

		return $request;
	}

	protected static function getNestedShapes(): array
	{
		return [
			'externalSettings' => ['externalId' => 'string', 'externalDateCreate' => 'string'],
		];
	}

	/**
	 * @return list<Error>
	 */
	private function checkResponsibleUserId(): array
	{
		if ($this->responsibleUserId === null)
		{
			return [];
		}

		return self::errorsOf((new MinValidator(1))->validate($this->responsibleUserId), 'responsibleUserId');
	}

	/**
	 * @return list<Error>
	 */
	private function checkExternalSettings(): array
	{
		$errors = [];

		$externalId = $this->externalSettings['externalId'] ?? null;
		if ($externalId !== null)
		{
			// sign takes the number "0" for an empty one and refuses to store it only after the document is registered
			$result = (new NotEmptyValidator())->validate($externalId);
			if ($result->isSuccess())
			{
				$result = (new LengthValidator(max: self::EXTERNAL_ID_MAX_LENGTH))->validate($externalId);
			}

			$errors = self::errorsOf($result, 'externalSettings.externalId');
		}

		$externalDate = $this->externalSettings['externalDateCreate'] ?? null;
		if ($externalDate !== null && !self::isAtomDate($externalDate))
		{
			$errors[] = new Error(
				'A date in the format YYYY-MM-DDThh:mm:ss+hh:mm is expected',
				'externalSettings.externalDateCreate',
			);
		}

		return $errors;
	}

	/**
	 * @return list<Error>
	 */
	private static function errorsOf(ValidationResult $result, string $field): array
	{
		return array_map(
			static fn(ValidationError $error): Error => $error->setCode($field),
			$result->getErrors(),
		);
	}

	private static function isAtomDate(string $value): bool
	{
		$date = \DateTimeImmutable::createFromFormat('!' . \DateTimeInterface::ATOM, $value);

		// the parse is lenient: it rolls February 30 over and takes a zone name, so only an exact round trip counts
		return $date !== false && $date->format(\DateTimeInterface::ATOM) === $value;
	}
}
