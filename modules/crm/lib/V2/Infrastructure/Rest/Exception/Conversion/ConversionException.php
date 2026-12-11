<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Infrastructure\Rest\Exception\Conversion;

use Bitrix\Crm\V2\Infrastructure\Rest\Response\Lead\ConvertResponse;
use Bitrix\Crm\V2\Internal\Service\Conversion\Lead\ConversionAction;
use Bitrix\Crm\V2\Internal\Service\Conversion\Lead\FailedStep;
use Bitrix\Crm\V2\Internal\Service\Conversion\Lead\FieldViolation;
use Bitrix\Crm\V2\Internal\Service\Conversion\Lead\LeadConversionException;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Web\Json;
use Bitrix\Rest\V3\DefaultLanguage;
use Bitrix\Rest\V3\Exception\EntityNotFoundException;
use Bitrix\Rest\V3\Exception\FeatureNotAvailableOnCurrentPlanException;
use Bitrix\Rest\V3\Exception\RestException;
use Bitrix\Rest\V3\Exception\SkipWriteToLogException;

/**
 * A refusal of `crm.lead.convert`: one class per reason of the service, so each reason has its own code.
 *
 * The phrases of all the reasons live in the language file of this class. A detail the service left
 * without a text is described here, by the reason, the field and the entity it is about.
 */
abstract class ConversionException extends RestException implements SkipWriteToLogException
{
	public const REASON = '';

	private const FALLBACK_LANGUAGE = 'ru';

	private const PHRASE_PREFIX = 'CRM_V2_REST_LEAD_CONVERT_';

	private const REASON_CLASSES = [
		LeadConversionException::LEADS_DISABLED => LeadsDisabledException::class,
		LeadConversionException::LEAD_ACCESS_DENIED => LeadAccessDeniedException::class,
		LeadConversionException::LEAD_STATUS_ACCESS_DENIED => LeadStatusAccessDeniedException::class,
		LeadConversionException::LEAD_ALREADY_CONVERTED => LeadAlreadyConvertedException::class,
		LeadConversionException::AUTOCREATION_DISABLED => AutocreationDisabledException::class,
		LeadConversionException::TARGET_CREATE_ACCESS_DENIED => TargetCreateAccessDeniedException::class,
		LeadConversionException::LINKED_ENTITY_NOT_FOUND => LinkedEntityNotFoundException::class,
		LeadConversionException::LINKED_ENTITY_CONFLICT => LinkedEntityConflictException::class,
		LeadConversionException::TARGET_NOT_SUPPORTED => TargetNotSupportedException::class,
		LeadConversionException::USER_FIELDS_SYNC_ACCESS_DENIED => UserFieldsSyncAccessDeniedException::class,
		LeadConversionException::LEAD_REQUIRED_FIELDS => LeadRequiredFieldsException::class,
		LeadConversionException::USER_FIELDS_NOT_SYNCHRONIZED => UserFieldsNotSynchronizedException::class,
		LeadConversionException::TARGET_FIELDS_INVALID => TargetFieldsInvalidException::class,
		LeadConversionException::CONVERSION_IN_PROGRESS => ConversionInProgressException::class,
		LeadConversionException::CONVERSION_FAILED => ConversionFailedException::class,
		LeadConversionException::CONVERSION_PARTIALLY_APPLIED => ConversionPartiallyAppliedException::class,
	];

	/** @var callable(int $entityTypeId, int $id): ?string */
	private $urlBuilder;

	/**
	 * @param callable(int $entityTypeId, int $id): ?string $urlBuilder
	 */
	final public function __construct(protected readonly LeadConversionException $refusal, callable $urlBuilder)
	{
		$this->urlBuilder = $urlBuilder;

		parent::__construct($refusal);
	}

	/**
	 * @param callable(int $entityTypeId, int $id): ?string $urlBuilder
	 */
	public static function fromDomain(
		LeadConversionException $refusal,
		int $leadId,
		callable $urlBuilder,
	): RestException
	{
		$reason = $refusal->getReason();
		if ($reason === LeadConversionException::LEADS_UNAVAILABLE_ON_PLAN)
		{
			return new FeatureNotAvailableOnCurrentPlanException($refusal);
		}
		if ($reason === LeadConversionException::NOT_FOUND)
		{
			return new EntityNotFoundException($leadId);
		}

		$class = self::REASON_CLASSES[$reason] ?? ConversionFailedException::class;

		return new $class($refusal, $urlBuilder);
	}

	public function getRegistryCode(): string
	{
		return strtoupper(str_replace('\\', '_', static::class));
	}

	public function output(?string $responseLanguage = null): array
	{
		$language = $responseLanguage ?? DefaultLanguage::get();
		$out = parent::output($language);

		$details = $this->buildDetails($language);
		if (!empty($details))
		{
			$out['details'] = $details;
		}

		return $out;
	}

	/**
	 * A client of MCP gets only the text of an error, so the details go into the text, as JSON.
	 */
	public function appendDetailsToMessage(string $language): void
	{
		$details = $this->buildDetails($language);
		if (empty($details))
		{
			return;
		}

		$this->message = $this->phrase(
			'MESSAGE_WITH_DETAILS',
			$language,
			[
				'#MESSAGE#' => rtrim($this->message, '.'),
				'#DETAILS#' => Json::encode($details, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
			],
		);
	}

	protected function buildDetails(string $language): array
	{
		$details = [];

		$entities = $this->refusal->getEntities();
		if (!empty($entities))
		{
			$details['entities'] = ConvertResponse::formatEntities($entities, $this->urlBuilder);
		}

		$violations = $this->refusal->getViolations();
		if (!empty($violations))
		{
			$details['fields'] = array_map(
				fn(FieldViolation $violation): array => [
					'entityTypeId' => $violation->entityTypeId,
					'field' => $violation->field,
					'title' => $violation->title,
					'message' => $this->describeViolation($violation, $language),
				],
				$violations,
			);
		}

		$failedStep = $this->refusal->getFailedStep();
		if ($failedStep !== null)
		{
			$details['failedStep'] = [
				'entityTypeId' => $failedStep->entityTypeId,
				'message' => $failedStep->message !== ''
					? $failedStep->message
					: $this->describeFailedStep($failedStep, $language),
			];
		}

		return $details;
	}

	protected function describeViolation(FieldViolation $violation, string $language): string
	{
		return $violation->message !== '' ? $violation->message : $this->phrase('FIELD_INVALID', $language);
	}

	protected function getMessagePhraseCode(): string
	{
		return self::PHRASE_PREFIX . static::REASON;
	}

	protected function getClassWithPhrase(): string
	{
		return self::class;
	}

	/**
	 * @param array<string, string>|null $replace
	 */
	protected function phrase(string $code, string $language, ?array $replace = null): string
	{
		$fileName = (new \ReflectionClass(self::class))->getFileName();
		foreach ([$language, self::FALLBACK_LANGUAGE] as $languageCode)
		{
			Loc::loadLanguageFile($fileName, $languageCode);
			$message = Loc::getMessage(self::PHRASE_PREFIX . $code, $replace, $languageCode);
			if ($message !== null)
			{
				return $message;
			}
		}

		return '';
	}

	private function describeFailedStep(FailedStep $step, string $language): string
	{
		$code = match ($step->entityTypeId)
		{
			\CCrmOwnerType::Lead => 'STEP_LEAD_FAILED',
			\CCrmOwnerType::Deal => $this->isCreated(\CCrmOwnerType::Deal)
				? 'STEP_DEAL_PRODUCTS_FAILED'
				: 'STEP_DEAL_FAILED',
			\CCrmOwnerType::Contact => 'STEP_CONTACT_FAILED',
			\CCrmOwnerType::Company => 'STEP_COMPANY_FAILED',
			default => 'STEP_FAILED',
		};

		return $this->phrase($code, $language);
	}

	private function isCreated(int $entityTypeId): bool
	{
		foreach ($this->refusal->getEntities() as $entity)
		{
			if ($entity->entityTypeId === $entityTypeId && $entity->action === ConversionAction::Created)
			{
				return true;
			}
		}

		return false;
	}
}
