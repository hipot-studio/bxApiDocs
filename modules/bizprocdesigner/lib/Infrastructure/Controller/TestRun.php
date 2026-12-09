<?php

declare(strict_types=1);

namespace Bitrix\BizprocDesigner\Infrastructure\Controller;

use Bitrix\Bizproc\Api\Enum\ErrorMessage;
use Bitrix\Bizproc\Public\Command\TestRun\SaveNodeSettingsCommand;
use Bitrix\Bizproc\Public\Provider\TestRun\NodeSettingsProvider;
use Bitrix\Bizproc\Public\Service\TemplateAccessService;
use Bitrix\Bizproc\Public\Service\TestRun\Dto\ActiveRun;
use Bitrix\Bizproc\Public\Service\TestRun\Dto\DocumentSource;
use Bitrix\Bizproc\Public\Service\TestRun\Dto\PrepareRequest;
use Bitrix\Bizproc\Public\Service\TestRun\Dto\ProductionValues;
use Bitrix\Bizproc\Public\Service\TestRun\Dto\ProductionValuesRequest;
use Bitrix\Bizproc\Public\Service\TestRun\Dto\RunForm;
use Bitrix\Bizproc\Public\Service\TestRun\Dto\RunSummary;
use Bitrix\Bizproc\Public\Service\TestRun\Dto\SavedRun;
use Bitrix\Bizproc\Public\Service\TestRun\Dto\StartRequest;
use Bitrix\Bizproc\Public\Service\TestRun\ErrorCode;
use Bitrix\Bizproc\Public\Service\TestRun\TestRunService;
use Bitrix\Bizproc\Workflow\Template\WorkflowTemplateDraftTable;
use Bitrix\BizprocDesigner\Internal\Config\Feature;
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

	private ?TestRunService $testRunService = null;
	private ?TemplateAccessService $accessService = null;
	private ?TemplateEditAccess $templateEditAccess = null;
	private array $draftTemplates = [];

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
			$this->addServiceErrors($result);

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
			$this->addServiceErrors($result);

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
			$this->addServiceErrors($result);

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
			$this->addServiceErrors($result);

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
			$this->addServiceErrors($result);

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
			$this->addServiceErrors($result);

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
			$this->addServiceErrors($result);

			return null;
		}

		return [
			'form' => $result->getData()['form']?->toArray(),
			...$this->pinnedActivitiesOf($templateId, $result),
		];
	}

	/** @return array{settingsPinnedActivities?: list<array{blockId: string, constructionId?: string}>} */
	private function pinnedActivitiesOf(int $templateId, Result $result): array
	{
		$paths = $result->getData()['settingsPinnedActivities'] ?? null;
		if (!is_array($paths))
		{
			return [];
		}

		$refs = [];
		$blockRules = [];
		foreach ($paths as $path)
		{
			$blockId = (string)$path[0];
			if (count($path) === 1)
			{
				$refs[] = ['blockId' => $blockId];

				continue;
			}

			$blockRules[$blockId] ??= $this->draftBlockRules($templateId, $blockId);
			$constructionId = $this->findActivityConstructionId(
				$blockRules[$blockId],
				(string)$path[array_key_last($path)],
			);
			if ($constructionId !== null)
			{
				$refs[] = ['blockId' => $blockId, 'constructionId' => $constructionId];
			}
		}

		return ['settingsPinnedActivities' => $refs];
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
		if (!array_key_exists($templateId, $this->draftTemplates))
		{
			$draft = WorkflowTemplateDraftTable::getLatestDraftWithDataByTemplateId($templateId);
			$this->draftTemplates[$templateId] = $draft['TEMPLATE_DATA']['TEMPLATE'] ?? null;
		}

		$template = $this->draftTemplates[$templateId];
		$block = is_array($template) ? \CBPWorkflowTemplateLoader::findActivityByName($template, $blockId) : null;
		$properties = is_array($block) ? ($block['Properties'] ?? null) : null;

		return is_array($properties) ? [$properties['Rules'] ?? null, $properties['Relations'] ?? null] : [];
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

	private function addServiceErrors(Result $result): void
	{
		foreach ($result->getErrors() as $error)
		{
			$customData = $error->getCustomData();
			if (!is_array($customData))
			{
				$this->addError($error);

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
