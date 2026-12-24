<?php

declare(strict_types=1);

namespace Bitrix\BizprocDesigner\Infrastructure\Controller;

use Bitrix\Bizproc\Api\Enum\ErrorMessage;
use Bitrix\Bizproc\Public\Command\TestRun\SaveNodeModesCommand;
use Bitrix\Bizproc\Public\Command\TestRun\SaveNodeSettingsCommand;
use Bitrix\Bizproc\Public\Provider\TestRun\NodeModesProvider;
use Bitrix\Bizproc\Public\Provider\TestRun\NodeSettingsProvider;
use Bitrix\Bizproc\Public\Service\TemplateAccessService;
use Bitrix\Bizproc\Public\Service\TestRun\Dto\ActiveRun;
use Bitrix\Bizproc\Public\Service\TestRun\Dto\DocumentSource;
use Bitrix\Bizproc\Public\Service\TestRun\Dto\FieldDescription;
use Bitrix\Bizproc\Public\Service\TestRun\Dto\NodeModesDraft;
use Bitrix\Bizproc\Public\Service\TestRun\Dto\PrepareRequest;
use Bitrix\Bizproc\Public\Service\TestRun\Dto\ProductionValues;
use Bitrix\Bizproc\Public\Service\TestRun\Dto\ProductionValuesRequest;
use Bitrix\Bizproc\Public\Service\TestRun\Dto\RunForm;
use Bitrix\Bizproc\Public\Service\TestRun\Dto\RunSummary;
use Bitrix\Bizproc\Public\Service\TestRun\Dto\SavedRun;
use Bitrix\Bizproc\Public\Service\TestRun\Dto\StartRequest;
use Bitrix\Bizproc\Public\Service\TestRun\ErrorCode;
use Bitrix\Bizproc\Public\Service\TestRun\InitialValueResolver;
use Bitrix\Bizproc\Public\Service\TestRun\TestRunService;
use Bitrix\Bizproc\Workflow\Template\WorkflowTemplateDraftTable;
use Bitrix\BizprocDesigner\Internal\Config\Feature;
use Bitrix\BizprocDesigner\Internal\Service\Activity\ReadableExpressionContextFactory;
use Bitrix\BizprocDesigner\Internal\Service\TemplateEditAccess;
use Bitrix\Main\Engine\ActionFilter;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Engine\JsonController;
use Bitrix\Main\Error;
use Bitrix\Main\Loader;
use Bitrix\Main\Result;

/**
 * A test run of a template from one of its trigger nodes. The sequence itself lives in {@see TestRunService};
 * the link to the document of a run is an address of the interface and so is left to the controller.
 */
class TestRun extends JsonController
{
	private const DOCUMENT_ID_PARTS = 3;
	private const ITEM_MODE_UNAVAILABLE = 'mode_unavailable';

	private ?TestRunService $testRunService = null;
	private ?TemplateAccessService $accessService = null;
	private ?TemplateEditAccess $templateEditAccess = null;
	private array $draftTemplates = [];
	private ?NodeModesDraft $nodeModesDraft = null;

	protected function init(): void
	{
		parent::init();

		Loader::requireModule('bizproc');
	}

	public function configureActions(): array
	{
		$postOnly = [
			'+prefilters' => [new ActionFilter\HttpMethod([ActionFilter\HttpMethod::METHOD_POST])],
		];

		return [
			'status' => $postOnly,
			'prepare' => $postOnly,
			'prepareRepeat' => $postOnly,
			'productionValues' => $postOnly,
			'start' => $postOnly,
			'finish' => $postOnly,
			'skipWait' => $postOnly,
			'answerTask' => $postOnly,
			'repeat' => $postOnly,
			'getNodeSettings' => $postOnly,
			'saveNodeSettings' => $postOnly,
			'getNodeModes' => $postOnly,
			'saveNodeModes' => $postOnly,
		];
	}

	public function statusAction(int $templateId): ?array
	{
		if ($this->refuseForbidden($templateId))
		{
			return null;
		}

		$result = $this->testRunService()->status($this->getUserId(), $templateId);
		if (!$result->isSuccess())
		{
			$this->addServiceErrors($result, $templateId);

			return null;
		}

		$activeRun = $result->getData()['activeRun'] ?? null;
		$savedRun = $result->getData()['savedRun'] ?? null;
		$lastRun = $result->getData()['lastRun'] ?? null;

		return [
			'activeRun' => $activeRun instanceof ActiveRun ? $this->withDocumentUrl($activeRun->toArray()) : null,
			'savedRun' => $savedRun instanceof SavedRun ? ['blockId' => $savedRun->blockId] : null,
			'lastRun' => is_array($lastRun) ? $this->withPlainSummary($lastRun) : null,
			...$this->pinnedActivitiesOf($templateId, $result),
		];
	}

	public function prepareAction(int $templateId, string $blockId): ?array
	{
		if ($this->refuseForbidden($templateId))
		{
			return null;
		}

		if ($this->refuseUneditableTemplate($templateId))
		{
			return null;
		}

		$result = $this->testRunService()->prepare(
			new PrepareRequest($this->getUserId(), $templateId, $blockId),
		);
		if (!$result->isSuccess())
		{
			$this->addServiceErrors($result, $templateId);

			return null;
		}

		/** @var RunForm $form */
		$form = $result->getData()['form'];

		return ['form' => $form->toArray()];
	}

	/** Answers as {@see self::prepareAction()}, with the inputs of the saved run a repeat goes with. */
	public function prepareRepeatAction(int $templateId): ?array
	{
		if ($this->refuseForbidden($templateId))
		{
			return null;
		}

		if ($this->refuseUneditableTemplate($templateId))
		{
			return null;
		}

		$result = $this->testRunService()->prepareRepeat($this->getUserId(), $templateId);
		if (!$result->isSuccess())
		{
			$this->addServiceErrors($result, $templateId);

			return null;
		}

		/** @var RunForm $form */
		$form = $result->getData()['form'];

		return ['form' => $form->toArray()];
	}

	public function productionValuesAction(
		int $templateId,
		string $blockId,
		int $draftId,
		int $draftRevision,
	): ?array
	{
		if ($this->refuseForbidden($templateId))
		{
			return null;
		}

		if ($this->refuseUneditableTemplate($templateId))
		{
			return null;
		}

		$result = $this->testRunService()->getProductionValues(new ProductionValuesRequest(
			$this->getUserId(), $templateId, $blockId, $draftId, $draftRevision,
		));
		if (!$result->isSuccess())
		{
			$this->addServiceErrors($result, $templateId);

			return null;
		}

		/** @var ProductionValues $values */
		$values = $result->getData()['productionValues'];

		return $values->toArray();
	}

	/**
	 * @param array $document `{source?, documentId}` to run on an existing document, `{source?, fields}` to create one,
	 *     empty for the document-less type
	 * @param string|null $planToken token of the plan of the form the author confirmed
	 */
	public function startAction(
		int $templateId,
		string $blockId,
		int $draftId,
		int $draftRevision,
		array $values = [],
		array $document = [],
		?string $planToken = null,
	): ?array
	{
		if ($this->refuseForbidden($templateId))
		{
			return null;
		}

		if ($this->refuseUneditableTemplate($templateId))
		{
			return null;
		}

		$documentId = $document['documentId'] ?? null;
		$documentFields = is_array($document['fields'] ?? null) ? $document['fields'] : [];

		$result = $this->testRunService()->start(new StartRequest(
			userId: $this->getUserId(),
			templateId: $templateId,
			blockId: $blockId,
			draftId: $draftId,
			draftRevision: $draftRevision,
			values: $values,
			documentSource: $this->documentSourceOf($document),
			documentFields: $documentFields,
			documentId: is_scalar($documentId) ? (string)$documentId : null,
			planToken: $planToken,
		));
		if (!$result->isSuccess())
		{
			$this->addServiceErrors($result, $templateId);

			return null;
		}

		return $this->withDocumentUrl($this->withPlainSummary($result->getData()));
	}

	/** A run is addressed by its session, so ownership of the session replaces the right to publish here. */
	public function finishAction(int $sessionId): ?array
	{
		if ($this->refuseForbidden(null))
		{
			return null;
		}

		$result = $this->testRunService()->finish($this->getUserId(), $sessionId);
		if (!$result->isSuccess())
		{
			$this->addServiceErrors($result);

			return null;
		}

		return [];
	}

	/** As {@see self::finishAction()}, the ownership of the session is the gate. */
	public function skipWaitAction(int $sessionId): ?array
	{
		if ($this->refuseForbidden(null))
		{
			return null;
		}

		$result = $this->testRunService()->skipWait($this->getUserId(), $sessionId);
		if (!$result->isSuccess())
		{
			$this->addServiceErrors($result);

			return null;
		}

		return $result->getData();
	}

	/**
	 * As {@see self::finishAction()}, the ownership of the session is the gate; the task is answered by its owner,
	 * the waiting executor, and the request carries the answer as the list of tasks posts it.
	 */
	public function answerTaskAction(int $sessionId, int $taskId, array $taskRequest = []): ?array
	{
		if ($this->refuseForbidden(null))
		{
			return null;
		}

		$result = $this->testRunService()->answerTask($this->getUserId(), $sessionId, $taskId, $taskRequest);
		if (!$result->isSuccess())
		{
			$this->addServiceErrors($result);

			return null;
		}

		return [];
	}

	/** Answers as {@see self::startAction()}; the token is the one of {@see self::prepareRepeatAction()}. */
	public function repeatAction(int $templateId, ?string $planToken = null): ?array
	{
		if ($this->refuseForbidden($templateId))
		{
			return null;
		}

		if ($this->refuseUneditableTemplate($templateId))
		{
			return null;
		}

		$result = $this->testRunService()->repeat($this->getUserId(), $templateId, $planToken);
		if (!$result->isSuccess())
		{
			$this->addServiceErrors($result, $templateId);

			return null;
		}

		return $this->withDocumentUrl($this->withPlainSummary($result->getData()));
	}

	public function getNodeSettingsAction(int $templateId, array $activityRef): ?array
	{
		if ($this->refuseNodeSettings($templateId))
		{
			return null;
		}

		$ref = $this->resolveActivityRef($templateId, $activityRef);
		$form = $ref === null
			? null
			: (new NodeSettingsProvider())->getForm($this->getUserId(), $templateId, $ref[0], $ref[1])
		;

		return ['form' => $form?->toArray()];
	}

	public function saveNodeSettingsAction(
		int $templateId,
		array $activityRef,
		int $draftId,
		int $draftRevision,
		int $expectedSettingsRevision,
		?array $settings = null,
	): ?array
	{
		if ($this->refuseNodeSettings($templateId))
		{
			return null;
		}

		if (Feature::instance()->isTestRunNodeModesAvailable())
		{
			$this->addError(ErrorMessage::ACCESS_DENIED->getCodedError());

			return null;
		}

		$ref = $this->resolveActivityRef($templateId, $activityRef);
		if ($ref === null)
		{
			$this->addError(ErrorCode::InvalidValues->createError());

			return null;
		}

		$result = (new SaveNodeSettingsCommand(
			$this->getUserId(),
			$templateId,
			$ref[0],
			$ref[1],
			$draftId,
			$draftRevision,
			$expectedSettingsRevision,
			$settings,
		))->run();
		if (!$result->isSuccess())
		{
			$this->addServiceErrors($result, $templateId);

			return null;
		}

		return [
			'form' => $result->getData()['form']?->toArray(),
			...$this->pinnedActivitiesOf($templateId, $result),
		];
	}

	/** The rows of the actions that have no ref in the editor are left out: the window cannot show them. */
	public function getNodeModesAction(int $templateId): ?array
	{
		if ($this->refuseNodeModes($templateId))
		{
			return null;
		}

		$provider = new NodeModesProvider(expressionReaderOf: $this->expressionReaderOf(...));
		$draft = $provider->findDraft($templateId);
		if ($draft === null)
		{
			$this->addError(ErrorCode::DraftNotFound->createError());

			return null;
		}

		$this->nodeModesDraft = $draft;
		$rows = $provider->getRowsOfDraft($this->getUserId(), $draft);

		return [
			...$rows,
			'currentUserId' => $this->getUserId(),
			'rows' => $this->rowsWithRefs($templateId, $rows['rows']),
		];
	}

	/**
	 * @param list<array{ref: mixed, expectedSettingsRevision: mixed, settings: mixed}> $items
	 */
	public function saveNodeModesAction(int $templateId, int $draftId, int $draftRevision, array $items = []): ?array
	{
		if ($this->refuseNodeModes($templateId))
		{
			return null;
		}

		$draft = (new NodeModesProvider())->findDraft($templateId);
		if ($draft === null)
		{
			$this->addError(ErrorCode::DraftNotFound->createError());

			return null;
		}

		$this->nodeModesDraft = $draft;
		$pathsByRefKey = [];
		foreach ($draft->getActivityPaths() as $path)
		{
			$activityName = count($path) === 1 ? null : (string)$path[array_key_last($path)];
			$pathsByRefKey[self::refKey((string)$path[0], $activityName)] = $path;
		}

		$commandItems = [];
		$refsByPath = [];
		$unknownItems = [];
		foreach ($items as $item)
		{
			$ref = is_array($item) && is_array($item['ref'] ?? null) ? $item['ref'] : null;
			if ($ref === null)
			{
				$this->addError(ErrorCode::InvalidValues->createError());

				return null;
			}

			$resolved = $this->resolveActivityRef($templateId, $ref);
			$path = $resolved === null ? null : ($pathsByRefKey[self::refKey(...$resolved)] ?? null);
			if ($path === null)
			{
				$unknownItems[] = ['ref' => $ref, 'code' => self::ITEM_MODE_UNAVAILABLE];

				continue;
			}

			$refsByPath[json_encode($path)] = $ref;
			$commandItems[] = [...$item, 'activityPath' => $path];
		}

		if ($unknownItems !== [])
		{
			$this->addError(ErrorCode::InvalidValues->createError(['items' => $unknownItems]));

			return null;
		}

		$result = (new SaveNodeModesCommand(
			$this->getUserId(),
			$templateId,
			$draftId,
			$draftRevision,
			$commandItems,
			$draft,
			$this->expressionReaderOf(...),
		))->run();
		if (!$result->isSuccess())
		{
			$this->addServiceErrors($result, $templateId, $refsByPath);

			return null;
		}

		return [
			'rows' => $this->rowsWithRefs($templateId, $result->getData()['rows'] ?? []),
			'settingsPinnedActivities' => $this->pinnedActivitiesOf($templateId, $result)['settingsPinnedActivities']
				?? [],
		];
	}

	/** @return array{settingsPinnedActivities?: list<array{blockId: string, constructionId?: string}>} */
	private function pinnedActivitiesOf(int $templateId, Result $result): array
	{
		$paths = $result->getData()['settingsPinnedActivities'] ?? null;

		return is_array($paths) ? ['settingsPinnedActivities' => $this->refsOf($templateId, $paths)] : [];
	}

	/**
	 * @param list<list<string>> $paths
	 * @return list<array{blockId: string, constructionId?: string}> the actions without a ref are left out
	 */
	private function refsOf(int $templateId, array $paths): array
	{
		return array_values(array_filter(array_map(
			fn(mixed $path): ?array => is_array($path) ? $this->refOf($templateId, $path) : null,
			$paths,
		)));
	}

	/** @return array{blockId: string, constructionId?: string}|null */
	private function refOf(int $templateId, array $path): ?array
	{
		$blockId = (string)($path[0] ?? '');
		if ($blockId === '' || count($path) === 1)
		{
			return $blockId === '' ? null : ['blockId' => $blockId];
		}

		$constructionId = $this->findActivityConstructionId(
			$this->draftBlockRules($templateId, $blockId),
			(string)$path[array_key_last($path)],
		);

		return $constructionId === null ? null : ['blockId' => $blockId, 'constructionId' => $constructionId];
	}

	private static function refKey(string $blockId, ?string $activityName): string
	{
		return (string)json_encode([$blockId, $activityName]);
	}

	private function rowsWithRefs(int $templateId, array $rows): array
	{
		$withRefs = [];
		foreach ($rows as $row)
		{
			$ref = $this->refOf($templateId, $row['activityPath']);
			if ($ref === null)
			{
				continue;
			}

			unset($row['activityPath']);
			$withRefs[] = [
				'ref' => $ref,
				...$row,
				'fields' => array_map(self::testRunFieldOf(...), $row['fields']),
			];
		}

		return $withRefs;
	}

	/** @param array{name: string, title: string, property: array, value: mixed, templateText?: ?string} $field */
	private static function testRunFieldOf(array $field): array
	{
		return [
			...(new FieldDescription(
				name: $field['name'],
				title: $field['title'],
				property: $field['property'],
				value: $field['value'],
				valueSource: \CBPHelper::isEmptyValue($field['value'])
					? InitialValueResolver::SOURCE_EMPTY
					: InitialValueResolver::SOURCE_DEFAULT
				,
			))->toArray(),
			'templateText' => $field['templateText'] ?? null,
		];
	}

	/**
	 * The readable form of an expression of the draft, as the settings of the node show it. The access to the
	 * template, and so to its document type, is checked before: {@see self::refuseNodeModes()}.
	 *
	 * @return \Closure(string): ?string
	 */
	private function expressionReaderOf(array $schema, array $documentType): \Closure
	{
		$context = null;
		$isContextBuilt = false;

		return function (string $expression) use ($schema, $documentType, &$context, &$isContextBuilt): ?string {
			if (!$isContextBuilt)
			{
				$context = (new ReadableExpressionContextFactory($this->getUserId()))->createForAuthorizedSchema(
					$schema,
					$documentType,
				);
				$isContextBuilt = true;
			}

			$readable = $context?->readableExpressionResolver?->resolve($expression);

			return $readable !== null
				&& $readable->isFullyResolved
				&& trim($readable->text) !== ''
				&& !str_contains($readable->text, '{=')
					? $readable->text
					: null
			;
		};
	}

	/** The reverse of {@see self::findConstructionActivityName()}. */
	private function findActivityConstructionId(mixed $value, string $activityName): ?string
	{
		if (!is_array($value))
		{
			return null;
		}

		$constructionId = $value['id'] ?? null;
		if (
			($value['expression']['activityData']['Name'] ?? null) === $activityName
			&& is_string($constructionId)
			&& $constructionId !== ''
		)
		{
			return $constructionId;
		}

		foreach ($value as $item)
		{
			$found = $this->findActivityConstructionId($item, $activityName);
			if ($found !== null)
			{
				return $found;
			}
		}

		return null;
	}

	/**
	 * A disabled feature and a missing right answer the same way, so neither the rollout of the feature nor
	 * the existence of the template can be read from the answer.
	 *
	 * @param int|null $templateId null where the action addresses a session and not a template
	 */
	private function refuseForbidden(?int $templateId): bool
	{
		$allowed = Feature::instance()->isTestRunAvailable()
			&& ($templateId === null || $this->accessService()->canPublish($templateId, $this->getUserId()))
		;

		if ($allowed)
		{
			return false;
		}

		$this->addError(ErrorMessage::ACCESS_DENIED->getCodedError());

		return true;
	}

	/**
	 * Only the actions that start a run are gated here: a run of a system template left from before stays
	 * observable and can be stopped. A missing template answers as a system one, as the right does.
	 */
	private function refuseUneditableTemplate(int $templateId): bool
	{
		if ($this->templateEditAccess()->resolve($templateId) !== null)
		{
			return false;
		}

		$this->addError(ErrorMessage::ACCESS_DENIED->getCodedError());

		return true;
	}

	private function refuseNodeSettings(int $templateId): bool
	{
		if ($this->refuseForbidden($templateId) || $this->refuseUneditableTemplate($templateId))
		{
			return true;
		}

		if (Feature::instance()->isTestRunSideEffectsAvailable())
		{
			return false;
		}

		$this->addError(ErrorMessage::ACCESS_DENIED->getCodedError());

		return true;
	}

	private function refuseNodeModes(int $templateId): bool
	{
		if ($this->refuseNodeSettings($templateId))
		{
			return true;
		}

		if (Feature::instance()->isTestRunNodeModesAvailable())
		{
			return false;
		}

		$this->addError(ErrorMessage::ACCESS_DENIED->getCodedError());

		return true;
	}

	/** @return array{0: string, 1: ?string}|null */
	private function resolveActivityRef(int $templateId, array $activityRef): ?array
	{
		$blockId = $activityRef['blockId'] ?? null;
		$constructionId = $activityRef['constructionId'] ?? null;
		if (!is_string($blockId) || $blockId === '')
		{
			return null;
		}

		if ($constructionId === null)
		{
			return [$blockId, null];
		}

		$activityName = is_string($constructionId)
			? $this->findConstructionActivityName($this->draftBlockRules($templateId, $blockId), $constructionId)
			: null
		;

		return $activityName === null ? null : [$blockId, $activityName];
	}

	private function draftBlockRules(int $templateId, string $blockId): array
	{
		$properties = $this->nodeModesDraft?->templateId === $templateId
			? $this->nodeModesDraft->findBlockProperties($blockId)
			: $this->findDraftBlockProperties($templateId, $blockId)
		;

		return is_array($properties) ? [$properties['Rules'] ?? null, $properties['Relations'] ?? null] : [];
	}

	private function findDraftBlockProperties(int $templateId, string $blockId): ?array
	{
		if (!array_key_exists($templateId, $this->draftTemplates))
		{
			$draft = WorkflowTemplateDraftTable::getLatestDraftWithDataByTemplateId($templateId);
			$this->draftTemplates[$templateId] = $draft['TEMPLATE_DATA']['TEMPLATE'] ?? null;
		}

		$template = $this->draftTemplates[$templateId];
		$block = is_array($template) ? \CBPWorkflowTemplateLoader::findActivityByName($template, $blockId) : null;
		$properties = is_array($block) ? ($block['Properties'] ?? null) : null;

		return is_array($properties) ? $properties : null;
	}

	private function findConstructionActivityName(mixed $value, string $constructionId): ?string
	{
		if (!is_array($value))
		{
			return null;
		}

		$activityName = $value['expression']['activityData']['Name'] ?? null;
		if (($value['id'] ?? null) === $constructionId && is_string($activityName) && $activityName !== '')
		{
			return $activityName;
		}

		foreach ($value as $item)
		{
			$found = $this->findConstructionActivityName($item, $constructionId);
			if ($found !== null)
			{
				return $found;
			}
		}

		return null;
	}

	private function documentSourceOf(array $document): string
	{
		if (is_string($document['source'] ?? null))
		{
			return $document['source'];
		}

		if (isset($document['documentId']))
		{
			return DocumentSource::SELECT;
		}

		return isset($document['fields']) ? DocumentSource::CREATE : DocumentSource::NONE;
	}

	/**
	 * @param int|null $templateId the template the activity paths of the errors are turned to refs by
	 * @param array<string, array> $refsByPath the refs the request addressed the activities by, by their paths
	 */
	private function addServiceErrors(Result $result, ?int $templateId = null, array $refsByPath = []): void
	{
		foreach ($result->getErrors() as $error)
		{
			$customData = $error->getCustomData();
			if (!is_array($customData))
			{
				$this->addError($error);

				continue;
			}

			if ($templateId !== null && (isset($customData['activityPaths']) || isset($customData['items'])))
			{
				$this->addError(new Error(
					$error->getMessage(),
					$error->getCode(),
					$this->withRefs($templateId, $customData, $refsByPath),
				));

				continue;
			}

			if ($error->getCode() === ErrorCode::ActiveRunExists->value)
			{
				$this->addError(new Error($error->getMessage(), $error->getCode(), [
					'activeRun' => $this->withDocumentUrl($customData),
				]));

				continue;
			}

			if ($error->getCode() === ErrorCode::StartFailed->value)
			{
				$this->addError(
					new Error($error->getMessage(), $error->getCode(), $this->withDocumentUrl($customData)),
				);

				continue;
			}

			$this->addError($error);
		}
	}

	/** The activity paths of the bizproc errors become the refs the editor addresses the actions by. */
	private function withRefs(int $templateId, array $customData, array $refsByPath): array
	{
		$refOf = fn(mixed $path): ?array => is_array($path)
			? ($refsByPath[json_encode($path)] ?? $this->refOf($templateId, $path))
			: null
		;
		if (is_array($customData['activityPaths'] ?? null))
		{
			$customData['refs'] = array_values(array_filter(array_map($refOf, $customData['activityPaths'])));
			unset($customData['activityPaths']);
		}

		if (is_array($customData['items'] ?? null))
		{
			$items = [];
			foreach ($customData['items'] as $item)
			{
				$ref = $refOf($item['activityPath'] ?? null);
				unset($item['activityPath']);
				if ($ref !== null)
				{
					$items[] = ['ref' => $ref, ...$item];
				}
			}
			$customData['items'] = $items;
		}

		return $customData;
	}

	private function withPlainSummary(array $run): array
	{
		if (($run['summary'] ?? null) instanceof RunSummary)
		{
			$run['summary'] = $run['summary']->toArray();
		}

		return $run;
	}

	private function withDocumentUrl(array $run): array
	{
		$run['documentUrl'] = $this->documentUrl($run['documentId'] ?? null);

		return $run;
	}

	private function documentUrl(mixed $documentId): ?string
	{
		if (!is_array($documentId) || count($documentId) !== self::DOCUMENT_ID_PARTS)
		{
			return null;
		}

		foreach ($documentId as $part)
		{
			if (\CBPHelper::isEmptyValue($part))
			{
				return null;
			}
		}

		$url = \CBPRuntime::getRuntime()->getDocumentService()->getDocumentAdminPage($documentId);

		return $url === '' ? null : $url;
	}

	private function testRunService(): TestRunService
	{
		return $this->testRunService ??= new TestRunService();
	}

	private function accessService(): TemplateAccessService
	{
		return $this->accessService ??= new TemplateAccessService();
	}

	private function templateEditAccess(): TemplateEditAccess
	{
		return $this->templateEditAccess ??= new TemplateEditAccess($this->accessService());
	}

	private function getUserId(): int
	{
		return (int)CurrentUser::get()->getId();
	}
}
