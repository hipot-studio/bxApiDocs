<?php

namespace Bitrix\BIConnector\Integration\Superset\Integrator\Request;

use Bitrix\BIConnector\Integration\Superset\Integrator\ActAsFailure;
use Bitrix\BIConnector\Integration\Superset\Integrator\SourceError;
use Bitrix\Main\Error;
use Bitrix\Main\Result;

/** @template T */
final class IntegratorResponse
{
	public const STATUS_OK = 200;
	public const STATUS_CREATED = 201;
	public const STATUS_IN_PROGRESS = 202;
	public const STATUS_BAD_REQUEST = 400;
	public const STATUS_NO_ACCESS = 403;
	public const STATUS_NOT_FOUND = 404;
	public const STATUS_LIMIT_EXCEEDED = 409;
	public const STATUS_UNPROCESSABLE_ENTITY = 422;
	public const STATUS_TOO_MANY_REQUESTS = 429;
	public const STATUS_REGISTER_REQUIRED = 470;
	public const STATUS_SERVER_ERROR = 500;
	public const STATUS_FROZEN = 555;
	public const STATUS_UNKNOWN = 520;
	public const STATUS_INNER_ERROR = 499;

	public const ERROR_SUPERSET_INSTANCE_UPDATING = 'SUPERSET_INSTANCE_UPDATING';
	public const UNAVAILABLE_REASON_UPDATING = 'updating';

	private int $status;

	/** @var Error[] */
	private array $errors;

	/** @var T|null */
	private mixed $data;

	private null|Result $requestResult = null;
	private ?array $sourceError = null;

	public function __construct(int $status = 0, $data = null, array $errors = [], ?array $sourceError = null)
	{
		$this->status = $status;
		$this->data = $data;
		$this->errors = $errors;
		$this->setSourceError($sourceError);
	}

	public function getSourceError(): ?array
	{
		if ($this->sourceError === null)
		{
			return null;
		}

		if (
			in_array($this->getStatus(), [401, self::STATUS_NO_ACCESS, self::STATUS_FROZEN,
				self::STATUS_REGISTER_REQUIRED], true)
			|| ActAsFailure::findMessage($this->errors) !== null
		)
		{
			return SourceError::normalize(null);
		}

		return $this->sourceError;
	}

	public function setSourceError(?array $sourceError): self
	{
		$this->sourceError = $sourceError === null ? null : SourceError::normalize($sourceError);

		return $this;
	}

	/** @return T|null */
	public function getData()
	{
		return $this->data;
	}

	public function getRequestResult(): null|Result
	{
		return $this->requestResult;
	}

	public function setRequestResult(null|Result $requestResult): self
	{
		$this->requestResult = $requestResult;

		return $this;
	}

	/**
	 * @param T|null $data
	 * @return static
	 */
	public function setData($data): self
	{
		$this->data = $data;
		return $this;
	}

	public function getStatus(): int
	{
		return $this->status === 0 ? self::STATUS_UNKNOWN : $this->status;
	}

	public function setStatus(mixed $status): self
	{
		$this->status = (int)$status;
		return $this;
	}

	public function addError(Error ...$error): self
	{
		$this->errors = [
			...$this->errors,
			...$error,
		];

		return $this;
	}

	public function hasErrors(): bool
	{
		return count($this->errors) > 0;
	}

	/**
	 * @return Error[]
	 */
	public function getErrors(): array
	{
		return $this->errors;
	}

	public function isMissingTableMetadata(): bool
	{
		if (
			$this->getStatus() !== self::STATUS_SERVER_ERROR
			|| count($this->errors) !== 1
			|| ActAsFailure::findMessage($this->errors) !== null
		)
		{
			return false;
		}

		if (($this->getSourceError()['code'] ?? null) === SourceError::TABLE_NOT_FOUND)
		{
			return true;
		}

		// The SQL suffix can echo the caller's table name.
		return preg_match(
			'/\A\(trino\.exceptions\.TrinoQueryError\) '
			. 'TrinoQueryError\(type=INTERNAL_ERROR, name=GENERIC_INTERNAL_ERROR, '
			. 'message="Got error from portal: NO_TABLE(?:\r?\nRequest ID: [a-zA-Z0-9_]+)?", '
			. 'query_id=[a-zA-Z0-9_]+\)(?:\r?\n|\z)/',
			$this->errors[array_key_first($this->errors)]->getMessage(),
		) === 1;
	}

	/**
	 * Whether the proxy reports the instance as frozen because the Superset version is being updated.
	 * A proxy that does not know the signal answers with a bare frozen status, and such an answer is not an update.
	 */
	public function isInstanceUpdating(): bool
	{
		if ($this->getStatus() !== self::STATUS_FROZEN)
		{
			return false;
		}

		foreach ($this->errors as $error)
		{
			if ($error->getCode() === self::ERROR_SUPERSET_INSTANCE_UPDATING)
			{
				return true;
			}
		}

		return is_array($this->data)
			&& ($this->data['unavailable_reason'] ?? null) === self::UNAVAILABLE_REASON_UPDATING
		;
	}
}
