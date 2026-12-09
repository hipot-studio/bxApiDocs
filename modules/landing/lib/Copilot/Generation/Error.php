<?php
declare(strict_types=1);

namespace Bitrix\Landing\Copilot\Generation;

use Bitrix\Landing\Copilot\Generation\Type\Errors;
use Bitrix\Landing\Copilot\Generation\Type\GenerationErrors;
use Bitrix\Main\Localization\Loc;

class Error
{
	private const LANG_PREFIX = 'LANDING_AI_SITE_ERROR_';
	private const DEFAULT_ERROR = 'LANDING_AI_SITE_ERROR';

	public string $code = '';
	public string $message = '';
	public array $customData = [];

	public function isCompanyQuota(): bool
	{
		return $this->code === 'LIMIT_IS_EXCEEDED_BAAS'
			&& ($this->customData['companyQuota']['scope'] ?? null) === 'company'
		;
	}

	public function throwIfCompanyQuotaExceeded(): void
	{
		if ($this->isCompanyQuota())
		{
			throw new GenerationException(GenerationErrors::requestQuotaExceeded, $this->message, [
				'errorText' => $this->message,
				'companyQuotaError' => $this->toArray(),
			]);
		}
	}

	public function getMessage(): string
	{
		return "{$this->code}: {$this->message}";
	}

	/**
	 * Arraylize data
	 * @return array
	 */
	public function toArray(): array
	{
		$data = [
			'code' => $this->code,
			'message' => $this->message,
		];
		if ($this->customData !== [])
		{
			$data['customData'] = $this->customData;
		}

		return $data;
	}

	/**
	 * Create object from array
	 * @param array $data
	 * @return Error
	 */
	public static function fromArray(array $data): Error
	{
		$dto = new self();
		$dto->code = (string)($data['code'] ?? '');
		$dto->message = $data['message'] ?? '';
		$dto->customData = is_array($data['customData'] ?? null) ? $data['customData'] : [];

		return $dto;
	}

	/**
	 * Get Error DTO with default message by code
	 * @param Errors|null $code - get enumerated code, or null for default Error
	 * @return Error
	 */
	public static function createError(?Errors $code = null): self
	{
		$error = new Error();

		if ($code)
		{
			$error->code = $code->name;
			$error->message = Loc::getMessage(self::LANG_PREFIX . $code->value) ?? '';
		}
		else
		{
			$error->code = self::DEFAULT_ERROR;
		}

		return $error;
	}
}
