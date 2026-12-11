<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Conversion\Lead;

final class LeadConversionException extends \RuntimeException
{
	public const LEADS_UNAVAILABLE_ON_PLAN = 'LEADS_UNAVAILABLE_ON_PLAN';
	public const LEADS_DISABLED = 'LEADS_DISABLED';
	public const NOT_FOUND = 'NOT_FOUND';
	public const LEAD_ACCESS_DENIED = 'LEAD_ACCESS_DENIED';
	public const LEAD_STATUS_ACCESS_DENIED = 'LEAD_STATUS_ACCESS_DENIED';
	public const LEAD_ALREADY_CONVERTED = 'LEAD_ALREADY_CONVERTED';
	public const AUTOCREATION_DISABLED = 'AUTOCREATION_DISABLED';
	public const TARGET_CREATE_ACCESS_DENIED = 'TARGET_CREATE_ACCESS_DENIED';
	public const LINKED_ENTITY_NOT_FOUND = 'LINKED_ENTITY_NOT_FOUND';
	public const LINKED_ENTITY_CONFLICT = 'LINKED_ENTITY_CONFLICT';
	public const TARGET_NOT_SUPPORTED = 'TARGET_NOT_SUPPORTED';
	public const USER_FIELDS_SYNC_ACCESS_DENIED = 'USER_FIELDS_SYNC_ACCESS_DENIED';
	public const LEAD_REQUIRED_FIELDS = 'LEAD_REQUIRED_FIELDS';
	public const USER_FIELDS_NOT_SYNCHRONIZED = 'USER_FIELDS_NOT_SYNCHRONIZED';
	public const TARGET_FIELDS_INVALID = 'TARGET_FIELDS_INVALID';
	public const CONVERSION_IN_PROGRESS = 'CONVERSION_IN_PROGRESS';
	public const CONVERSION_FAILED = 'CONVERSION_FAILED';
	public const CONVERSION_PARTIALLY_APPLIED = 'CONVERSION_PARTIALLY_APPLIED';

	/**
	 * @param FieldViolation[] $violations
	 * @param ConvertedEntity[] $entities created or linked so far, or by an earlier conversion of the lead
	 */
	public function __construct(
		private readonly string $reason,
		private readonly array $violations = [],
		private readonly array $entities = [],
		private readonly ?FailedStep $failedStep = null,
		private readonly bool $leadConverted = false,
		?\Throwable $previous = null,
	)
	{
		parent::__construct($reason, 0, $previous);
	}

	public function getReason(): string
	{
		return $this->reason;
	}

	/**
	 * @return FieldViolation[]
	 */
	public function getViolations(): array
	{
		return $this->violations;
	}

	/**
	 * @return ConvertedEntity[]
	 */
	public function getEntities(): array
	{
		return $this->entities;
	}

	public function getFailedStep(): ?FailedStep
	{
		return $this->failedStep;
	}

	public function isLeadConverted(): bool
	{
		return $this->leadConverted;
	}
}
