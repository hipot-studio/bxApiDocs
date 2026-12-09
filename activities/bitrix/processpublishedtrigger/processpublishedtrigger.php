<?php

declare(strict_types=1);

use Bitrix\Bizproc\Activity\Trigger\TriggerParameters;
use Bitrix\Bizproc\Error;
use Bitrix\Bizproc\FieldType;
use Bitrix\Bizproc\Internal\Service\ProcessControl\PublicationLimit;
use Bitrix\Bizproc\Internal\Service\ProcessControl\PublicationPause;
use Bitrix\Bizproc\Internal\Entity\Workflow\ExecutionPayload;
use Bitrix\Bizproc\Public\Activity\Trigger\ContextFields\ProcessControlTrigger;
use Bitrix\Bizproc\Public\Activity\Trigger\ContextFields\ProcessPublishedTrigger;
use Bitrix\Bizproc\Public\Activity\Trigger\ProcessControl\BaseProcessControlTrigger;
use Bitrix\Bizproc\Public\Entity\ProcessControl\ProcessControlEvent;
use Bitrix\Bizproc\Public\Entity\ProcessControl\ProcessControlEventKind;
use Bitrix\Bizproc\Public\Entity\WorkflowTemplate\TemplatePublicationMode;
use Bitrix\Bizproc\Public\Entity\WorkflowTemplate\TemplatePublicationSource;
use Bitrix\Bizproc\Public\Service\Analytics\EditorLink;
use Bitrix\Bizproc\Result;
use Bitrix\Main\Application;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Engine\UrlManager;
use Bitrix\Main\Localization\Loc;

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

/**
 * The node «Шаблон опубликован»: starts the handler when the common version of a source template is published from
 * the editor or through REST, the type of the publication and its publisher being among the selected ones.
 *
 * The event has no run: the fields come from the snapshot of the publication the event carries
 * ({@see \Bitrix\Bizproc\Public\Entity\WorkflowTemplate\TemplatePublication::toArray()}), so they are the ones of
 * the moment of the publication even when the source is gone by the start.
 */
class CBPProcessPublishedTrigger extends BaseProcessControlTrigger
{
	public const ERROR_NOT_MATCHED = 'process_published_not_matched';
	public const ERROR_TYPE_UNKNOWN = 'process_published_type_unknown';
	public const ERROR_USER_INVALID = 'process_published_user_invalid';

	/**
	 * How long after the publication with the stop the own start of the template waits, in seconds: past the
	 * boundary of the stop the editor sets (the moment of the publication plus 5 s) by a margin of 15 s, no less
	 * than the 10 s of criterion 9, so the stop of the old processes does not catch the new run.
	 */
	public const DEFERRED_START_AFTER = 20;

	private const USER_PATTERN = '/^user_([0-9]+)$/D';
	private const EDITOR_URL_TEMPLATE = '%s?ID=%d';

	public function __construct($name)
	{
		parent::__construct($name);

		$this->arProperties[ProcessPublishedTrigger::PROPERTY_PUBLICATION_TYPES] = [];
		$this->arProperties[ProcessPublishedTrigger::PROPERTY_PUBLISHED_BY_USERS] = [];
		foreach (self::getOwnReturn() as $fieldName => $field)
		{
			$this->arProperties[$fieldName] = null;
			$this->setPropertiesTypes([$fieldName => $field]);
		}
	}

	public static function getEventKind(): ProcessControlEventKind
	{
		return ProcessControlEventKind::TemplatePublished;
	}

	public static function hasRunFields(): bool
	{
		return false;
	}

	/**
	 * The own fields of the node, for the RETURN of the description and the types of the properties.
	 *
	 * @return array<string, array>
	 */
	public static function getOwnReturn(): array
	{
		return [
			ProcessPublishedTrigger::FIELD_TEMPLATE_EDITOR_URL => [
				'Name' => (string)Loc::getMessage('BIZPROC_PROCESS_PUBLISHED_TRIGGER_FIELD_TEMPLATE_EDITOR_URL'),
				'Type' => FieldType::STRING,
			],
			ProcessPublishedTrigger::FIELD_PUBLISHED_BY => [
				'Name' => (string)Loc::getMessage('BIZPROC_PROCESS_PUBLISHED_TRIGGER_FIELD_PUBLISHED_BY'),
				'Type' => FieldType::USER,
			],
			ProcessPublishedTrigger::FIELD_PUBLICATION_TYPE => [
				'Name' => (string)Loc::getMessage('BIZPROC_PROCESS_PUBLISHED_TRIGGER_FIELD_PUBLICATION_TYPE'),
				'Type' => FieldType::SELECT,
				'Options' => self::getModeOptions(),
			],
			ProcessPublishedTrigger::FIELD_IS_FIRST_PUBLICATION => [
				'Name' => (string)Loc::getMessage('BIZPROC_PROCESS_PUBLISHED_TRIGGER_FIELD_IS_FIRST_PUBLICATION'),
				'Type' => FieldType::BOOL,
			],
			ProcessPublishedTrigger::FIELD_TERMINATION_SCHEDULED => [
				'Name' => (string)Loc::getMessage('BIZPROC_PROCESS_PUBLISHED_TRIGGER_FIELD_TERMINATION_SCHEDULED'),
				'Type' => FieldType::BOOL,
			],
			ProcessPublishedTrigger::FIELD_PUBLICATION_SOURCE => [
				'Name' => (string)Loc::getMessage('BIZPROC_PROCESS_PUBLISHED_TRIGGER_FIELD_PUBLICATION_SOURCE'),
				'Type' => FieldType::SELECT,
				'Options' => self::getSourceOptions(),
			],
		];
	}

	/**
	 * The prefilter of the published node by the same rule as {@see self::checkOwnApplyRules()}, on the properties and
	 * the snapshot alone, with no query. An event without a snapshot is kept: the own rules refuse it later.
	 */
	public static function matchesEvent(array $properties, ProcessControlEvent $event): bool
	{
		$publication = $event->payload[ProcessPublishedTrigger::PAYLOAD_PUBLICATION] ?? null;
		if (!is_array($publication))
		{
			return true;
		}

		return self::matchesPublication($properties, $publication);
	}

	/**
	 * The pause of the pair (handler, source), ADR §3.8, then the limit of the handler, ADR §3.9: a publication
	 * through REST does not start a handler whose pair is in the pause, nor one that has used up its limit of the
	 * window; the handlers refused by the pause are not counted into the limit, the ones refused by the limit keep
	 * the pause begun. A publication from the editor starts every handler and restarts the pause, the limit is not
	 * asked. The admitted handlers alone come here, so a refusal for the right begins no pause and is not counted.
	 *
	 * @param list<int> $handlerTemplateIds
	 * @return array<int, string> {@see ProcessPublishedTrigger::REFUSAL_PUBLICATION_PAUSED} by the paused handlers,
	 *     {@see ProcessPublishedTrigger::REFUSAL_PUBLICATION_LIMIT_REACHED} by the ones beyond their limit
	 */
	public static function claimStarts(ProcessControlEvent $event, array $handlerTemplateIds): array
	{
		// The source is never taken from the request: the editor intent is made by the ajax controller of the
		// designer only, the REST action makes the REST one. Anything else counts as REST and is limited.
		$publication = $event->payload[ProcessPublishedTrigger::PAYLOAD_PUBLICATION] ?? null;
		$source = is_array($publication)
			? TemplatePublicationSource::tryFrom((string)($publication['source'] ?? ''))
			: null;
		$isEditor = $source === TemplatePublicationSource::Editor;

		$locator = ServiceLocator::getInstance();
		$paused = $locator->get(PublicationPause::class)->claim(
			$event->sourceTemplateId,
			$handlerTemplateIds,
			$isEditor,
		);
		$refusals = array_fill_keys($paused, ProcessPublishedTrigger::REFUSAL_PUBLICATION_PAUSED);
		if ($isEditor)
		{
			return $refusals;
		}

		$claimed = array_values(array_diff(array_map('intval', $handlerTemplateIds), $paused));
		try
		{
			$limited = $claimed === [] ? [] : $locator->get(PublicationLimit::class)->claim($claimed);
		}
		catch (\Throwable $exception)
		{
			// A failing limit limits nobody, the pause keeps its refusals: the hook as a whole fails open.
			Application::getInstance()->getExceptionHandler()->writeToLog($exception);
			$limited = [];
		}

		return $refusals + array_fill_keys($limited, ProcessPublishedTrigger::REFUSAL_PUBLICATION_LIMIT_REACHED);
	}

	/**
	 * A publication with the stop defers the start of the template itself, ADR §3.10: the stop takes the processes
	 * of the template started before its boundary, and the own start made at once would be one of them. The start
	 * is put off till {@see self::DEFERRED_START_AFTER} seconds after the publication; the pause and the limit have
	 * counted it already, at the publication. Other handlers and other publications are started at once.
	 *
	 * @param list<int> $handlerTemplateIds
	 * @return array<int, int> the moment of the own start by the source, Unix time; none for other publications
	 */
	public static function deferStarts(ProcessControlEvent $event, array $handlerTemplateIds): array
	{
		$publication = $event->payload[ProcessPublishedTrigger::PAYLOAD_PUBLICATION] ?? null;
		$mode = is_array($publication) ? TemplatePublicationMode::tryFrom((string)($publication['mode'] ?? '')) : null;
		if (
			$mode !== TemplatePublicationMode::WithStop
			|| !in_array($event->sourceTemplateId, array_map('intval', $handlerTemplateIds), true)
		)
		{
			return [];
		}

		$publishedAt = $publication['publishedAt'] ?? null;
		$publishedAt = is_int($publishedAt) && $publishedAt > 0 ? $publishedAt : $event->occurredAt->getTimestamp();

		return [$event->sourceTemplateId => $publishedAt + self::DEFERRED_START_AFTER];
	}

	public static function getClaimRefusal(): string
	{
		return ProcessPublishedTrigger::REFUSAL_PUBLICATION_PAUSED;
	}

	protected static function getOwnPropertiesMap(array $documentType, array $context = []): array
	{
		return [
			ProcessPublishedTrigger::PROPERTY_PUBLICATION_TYPES => [
				'Name' => (string)Loc::getMessage('BIZPROC_PROCESS_PUBLISHED_TRIGGER_PROPERTY_PUBLICATION_TYPES'),
				'FieldName' => ProcessPublishedTrigger::PROPERTY_PUBLICATION_TYPES,
				'Type' => FieldType::SELECT,
				'Required' => false,
				'Multiple' => true,
				'Options' => self::getPublicationTypeOptions(),
				'Default' => [],
			],
			ProcessPublishedTrigger::PROPERTY_PUBLISHED_BY_USERS => [
				'Name' => (string)Loc::getMessage('BIZPROC_PROCESS_PUBLISHED_TRIGGER_PROPERTY_PUBLISHED_BY_USERS'),
				'FieldName' => ProcessPublishedTrigger::PROPERTY_PUBLISHED_BY_USERS,
				'Type' => FieldType::USER,
				'Required' => false,
				'Multiple' => true,
				'Default' => [],
			],
		];
	}

	protected static function validateOwnProperties(array $properties, ?\CBPWorkflowTemplateUser $user): array
	{
		$errors = [];

		$knownTypes = ProcessPublishedTrigger::getPublicationTypeFilters();
		foreach (self::readValues($properties[ProcessPublishedTrigger::PROPERTY_PUBLICATION_TYPES] ?? null) as $type)
		{
			if (!is_string($type) || !in_array($type, $knownTypes, true))
			{
				$errors[] = [
					'code' => self::ERROR_TYPE_UNKNOWN,
					'parameter' => ProcessPublishedTrigger::PROPERTY_PUBLICATION_TYPES,
					'message' => (string)Loc::getMessage('BIZPROC_PROCESS_PUBLISHED_TRIGGER_ERROR_TYPE_UNKNOWN'),
				];

				break;
			}
		}

		foreach (self::readValues($properties[ProcessPublishedTrigger::PROPERTY_PUBLISHED_BY_USERS] ?? null) as $value)
		{
			if (self::toUserId($value) === null)
			{
				$errors[] = [
					'code' => self::ERROR_USER_INVALID,
					'parameter' => ProcessPublishedTrigger::PROPERTY_PUBLISHED_BY_USERS,
					'message' => (string)Loc::getMessage('BIZPROC_PROCESS_PUBLISHED_TRIGGER_ERROR_USER_INVALID'),
				];

				break;
			}
		}

		return $errors;
	}

	protected function checkOwnApplyRules(TriggerParameters $parameters): Result
	{
		$publication = $parameters->get(ProcessPublishedTrigger::PAYLOAD_PUBLICATION);
		if (!is_array($publication) || !self::matchesPublication($this->arProperties, $publication))
		{
			return Result::createError(
				new Error('the publication does not match the conditions of the node', self::ERROR_NOT_MATCHED),
			);
		}

		return Result::createOk();
	}

	/**
	 * The name of the template is the one of the version just published, not the one the base reads at the start.
	 */
	protected function applyOwnEventData(array $eventData): void
	{
		$publication = $eventData[ProcessPublishedTrigger::PAYLOAD_PUBLICATION] ?? null;
		$publication = is_array($publication) ? $publication : [];

		if (is_string($publication['templateName'] ?? null))
		{
			$this->arProperties[ProcessControlTrigger::FIELD_TEMPLATE_NAME] = $publication['templateName'];
		}

		$templateId = (int)($publication['templateId'] ?? 0);
		$publishedBy = (int)($publication['publishedBy'] ?? 0);
		$mode = TemplatePublicationMode::tryFrom((string)($publication['mode'] ?? ''));
		$source = TemplatePublicationSource::tryFrom((string)($publication['source'] ?? ''));

		$this->arProperties[ProcessPublishedTrigger::FIELD_TEMPLATE_EDITOR_URL] = self::buildEditorUrl($templateId);
		$this->arProperties[ProcessPublishedTrigger::FIELD_PUBLISHED_BY]
			= $publishedBy > 0 ? 'user_' . $publishedBy : null;
		$this->arProperties[ProcessPublishedTrigger::FIELD_PUBLICATION_TYPE] = $mode?->value;
		$this->arProperties[ProcessPublishedTrigger::FIELD_IS_FIRST_PUBLICATION]
			= self::isTrue($publication['isFirst'] ?? null) ? 'Y' : 'N';
		$this->arProperties[ProcessPublishedTrigger::FIELD_TERMINATION_SCHEDULED]
			= self::isTrue($publication['terminationScheduled'] ?? null) ? 'Y' : 'N';
		$this->arProperties[ProcessPublishedTrigger::FIELD_PUBLICATION_SOURCE] = $source?->value;
	}

	/**
	 * The test values are static and know no template: the link to the template under test is put over the empty
	 * one of {@see self::getOwnTestRunValues()} here.
	 */
	public function executeWithPayload(ExecutionPayload $payload)
	{
		$testRun = $this->getTestRunContext();
		if ($testRun === null || !$testRun->isStartNode($this))
		{
			return parent::executeWithPayload($payload);
		}

		$templateId = (int)$this->getWorkflowTemplateId() ?: (int)$this->workflow?->getTemplateId();
		$this->setTestRunContext(
			$testRun->withValues([
				ProcessPublishedTrigger::FIELD_TEMPLATE_EDITOR_URL => self::buildEditorUrl($templateId),
			]),
		);

		return parent::executeWithPayload($payload);
	}

	/**
	 * A test run is an ordinary publication from the editor of a template that has been published before, made by
	 * the one who tests.
	 */
	protected static function getOwnTestRunValues(): array
	{
		$userId = (int)CurrentUser::get()->getId();

		return [
			ProcessPublishedTrigger::FIELD_TEMPLATE_EDITOR_URL => '',
			ProcessPublishedTrigger::FIELD_PUBLISHED_BY => $userId > 0 ? 'user_' . $userId : null,
			ProcessPublishedTrigger::FIELD_PUBLICATION_TYPE => TemplatePublicationMode::Regular->value,
			ProcessPublishedTrigger::FIELD_IS_FIRST_PUBLICATION => 'N',
			ProcessPublishedTrigger::FIELD_TERMINATION_SCHEDULED => 'N',
			ProcessPublishedTrigger::FIELD_PUBLICATION_SOURCE => TemplatePublicationSource::Editor->value,
		];
	}

	/**
	 * The modes selected are joined by OR, none selected being any; «только первая» is joined to them by AND; the
	 * publisher is to be one of the selected users, none selected being anybody.
	 *
	 * @param array $properties the properties of the node
	 * @param array $publication the snapshot of the publication
	 */
	private static function matchesPublication(array $properties, array $publication): bool
	{
		$types = array_filter(
			self::readValues($properties[ProcessPublishedTrigger::PROPERTY_PUBLICATION_TYPES] ?? null),
			'is_string',
		);
		$modes = array_values(array_intersect(
			$types,
			[TemplatePublicationMode::Regular->value, TemplatePublicationMode::WithStop->value],
		));
		$isFirstOnly = in_array(ProcessPublishedTrigger::FILTER_FIRST_ONLY, $types, true);

		$mode = (string)($publication['mode'] ?? '');
		if ($modes !== [] && !in_array($mode, $modes, true))
		{
			return false;
		}

		if ($isFirstOnly && !self::isTrue($publication['isFirst'] ?? null))
		{
			return false;
		}

		$users = self::readValues($properties[ProcessPublishedTrigger::PROPERTY_PUBLISHED_BY_USERS] ?? null);
		if ($users === [])
		{
			return true;
		}

		$publishedBy = (int)($publication['publishedBy'] ?? 0);
		foreach ($users as $user)
		{
			if ($publishedBy > 0 && self::toUserId($user) === $publishedBy)
			{
				return true;
			}
		}

		return false;
	}

	/**
	 * @return list<mixed> the non-empty values of a property, a single one included
	 */
	private static function readValues(mixed $value): array
	{
		$values = is_array($value) ? $value : [$value];

		return array_values(array_filter(
			$values,
			static fn(mixed $item): bool => $item !== null && $item !== '' && $item !== [],
		));
	}

	private static function toUserId(mixed $value): ?int
	{
		if (!is_string($value) || preg_match(self::USER_PATTERN, $value, $matches) !== 1)
		{
			return null;
		}

		$userId = (int)$matches[1];

		return $userId > 0 ? $userId : null;
	}

	private static function isTrue(mixed $value): bool
	{
		return $value === true || $value === 'Y';
	}

	private static function buildEditorUrl(int $templateId): string
	{
		if ($templateId <= 0)
		{
			return '';
		}

		return
			UrlManager::getInstance()->getHostUrl()
			. sprintf(self::EDITOR_URL_TEMPLATE, EditorLink::PATH, $templateId)
		;
	}

	/**
	 * @return array<string, string>
	 */
	private static function getModeOptions(): array
	{
		return [
			TemplatePublicationMode::Regular->value
				=> (string)Loc::getMessage('BIZPROC_PROCESS_PUBLISHED_TRIGGER_TYPE_REGULAR'),
			TemplatePublicationMode::WithStop->value
				=> (string)Loc::getMessage('BIZPROC_PROCESS_PUBLISHED_TRIGGER_TYPE_WITH_STOP'),
		];
	}

	/**
	 * @return array<string, string>
	 */
	private static function getPublicationTypeOptions(): array
	{
		return [
			...self::getModeOptions(),
			ProcessPublishedTrigger::FILTER_FIRST_ONLY
				=> (string)Loc::getMessage('BIZPROC_PROCESS_PUBLISHED_TRIGGER_TYPE_FIRST_ONLY'),
		];
	}

	/**
	 * @return array<string, string>
	 */
	private static function getSourceOptions(): array
	{
		return [
			TemplatePublicationSource::Editor->value
				=> (string)Loc::getMessage('BIZPROC_PROCESS_PUBLISHED_TRIGGER_SOURCE_EDITOR'),
			TemplatePublicationSource::Rest->value
				=> (string)Loc::getMessage('BIZPROC_PROCESS_PUBLISHED_TRIGGER_SOURCE_REST'),
		];
	}
}
