<?php

namespace Bitrix\Crm\Controller\Autorun\Dto;

use Bitrix\Crm\Dto\Dto;
use Bitrix\Crm\Dto\Caster;
use Bitrix\Main\Error;

final class Progress extends Dto
{
	public int $lastId = 0;
	public int $processedCount = 0;
	public ?int $totalCount = null;
	public int $succeededCount = 0;
	public int $failedCount = 0;
	public int $sequence = 0;
	public string $status = 'PREPARED';
	public array $handlerState = [];
	public array $operationErrors = [];
	private array $errors = [];
	private array $successIds = [];
	private array $errorIds = [];

	public function getCastByPropertyName(string $propertyName): ?Caster
	{
		return in_array($propertyName, ['handlerState', 'operationErrors'], true)
			? new Caster\RawArrayCaster()
			: parent::getCastByPropertyName($propertyName)
		;
	}

	public function getErrors(): array
	{
		return $this->errors;
	}

	public function hasErrors(): bool
	{
		return !empty($this->errors);
	}

	public function addError(Error $error): void
	{
		$this->errors[] = $error;
	}

	public function getSuccessIds(): array
	{
		return $this->successIds;
	}

	public function hasSuccessIds(): bool
	{
		return !empty($this->successIds);
	}

	public function addSuccessId(int $id): void
	{
		$this->successIds[] = $id;
	}

	public function getErrorIds(): array
	{
		return $this->errorIds;
	}

	public function hasErrorIds(): bool
	{
		return !empty($this->errorIds);
	}

	public function addErrorId(int $id): void
	{
		$this->errorIds[] = $id;
	}
}
