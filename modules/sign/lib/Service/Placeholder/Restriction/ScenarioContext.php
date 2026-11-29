<?php

namespace Bitrix\Sign\Service\Placeholder\Restriction;

use Bitrix\Main\Application;
use Bitrix\Sign\Helper\Field\NameHelper;
use Bitrix\Sign\Type\Document\ExternalDateCreateSourceType;
use Bitrix\Sign\Type\Document\ExternalIdSourceType;
use Bitrix\Sign\Type\Document\InitiatedByType;

/**
 * Signing scenario axes a placeholder restriction rule may depend on.
 *
 * Pure data: built by ScenarioContextFactory, never reads storage itself.
 * $isMassDocument denotes a shared B2E document (order scheme), not the signer count.
 * It is tri-state: null means the B2E scheme is not resolved yet.
 */
class ScenarioContext
{
	public readonly ?array $registeredSignerFieldNames;

	public function __construct(
		public readonly ?string $scenario = null,
		public readonly InitiatedByType $initiatedByType = InitiatedByType::COMPANY,
		public readonly ?bool $isMassDocument = null,
		public readonly ?ExternalIdSourceType $externalIdSourceType = null,
		public readonly ?ExternalDateCreateSourceType $externalDateCreateSourceType = null,
		public readonly string $region = '',
		public readonly ?string $providerCode = null,
		public readonly ?int $hcmLinkCompanyId = null,
		?array $registeredSignerFieldNames = null,
	)
	{
		$this->registeredSignerFieldNames = self::normaliseRegisteredNames($registeredSignerFieldNames);
	}

	public static function fromAxes(
		?string $scenario = null,
		InitiatedByType $initiatedByType = InitiatedByType::COMPANY,
		?bool $isMassDocument = null,
		?ExternalIdSourceType $externalIdSourceType = null,
		?ExternalDateCreateSourceType $externalDateCreateSourceType = null,
		?string $region = null,
		?string $providerCode = null,
		?int $hcmLinkCompanyId = null,
		?array $registeredSignerFieldNames = null,
	): self
	{
		return new self(
			scenario: $scenario,
			initiatedByType: $initiatedByType,
			isMassDocument: $isMassDocument,
			externalIdSourceType: $externalIdSourceType,
			externalDateCreateSourceType: $externalDateCreateSourceType,
			region: $region ?? self::resolveRegion(),
			providerCode: $providerCode,
			hcmLinkCompanyId: $hcmLinkCompanyId,
			registeredSignerFieldNames: $registeredSignerFieldNames,
		);
	}

	public static function resolveRegion(): string
	{
		return (string)Application::getInstance()->getLicense()->getRegion();
	}

	public function isMassAxisResolved(): bool
	{
		return $this->isMassDocument !== null;
	}

	public function isInitiatedByEmployee(): bool
	{
		return $this->initiatedByType->isEmployee();
	}

	public function withHcmLinkCompanyId(?int $hcmLinkCompanyId): self
	{
		return new self(
			scenario: $this->scenario,
			initiatedByType: $this->initiatedByType,
			isMassDocument: $this->isMassDocument,
			externalIdSourceType: $this->externalIdSourceType,
			externalDateCreateSourceType: $this->externalDateCreateSourceType,
			region: $this->region,
			providerCode: $this->providerCode,
			hcmLinkCompanyId: $hcmLinkCompanyId,
			registeredSignerFieldNames: $hcmLinkCompanyId === $this->hcmLinkCompanyId
				? $this->registeredSignerFieldNames : null,
		);
	}

	private static function normaliseRegisteredNames(?array $names): ?array
	{
		if ($names === null)
		{
			return null;
		}
		$normalised = [];
		foreach ($names as $name)
		{
			if (!is_string($name) || !NameHelper::isValidFieldName($name))
			{
				return null;
			}
			$field = NameHelper::parse($name);
			$normalised[NameHelper::create($field['blockCode'], $field['fieldType'], $field['party'],
				$field['fieldCode'], $field['subfieldCode'])] = true;
		}
		$result = array_keys($normalised);
		sort($result, SORT_STRING);

		return $result;
	}
}
