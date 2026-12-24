<?php

declare(strict_types=1);

namespace Bitrix\BizprocDesigner\Infrastructure\Controller;

use Bitrix\Bizproc\FieldType;
use Bitrix\Bizproc\Public\Activity\ActivityControlDto;
use Bitrix\Bizproc\Public\Service\TemplateAccessService;
use Bitrix\Bizproc\Public\Service\TemplateBlock\TemplateBlockEditService;
use Bitrix\Bizproc\Workflow\Template\Entity\WorkflowTemplateTable;
use Bitrix\Bizproc\Workflow\Template\WorkflowTemplateDraftTable;
use Bitrix\BizprocDesigner\Internal\Service\Activity\NodeSettingsAccess;
use Bitrix\BizprocDesigner\Internal\Service\Activity\NodeSettingsAccessMode;
use Bitrix\BizprocDesigner\Internal\Service\Activity\NodeSettingsDecision;
use Bitrix\BizprocDesigner\Internal\Service\Activity\NodeSettingsGrant;
use Bitrix\BizprocDesigner\Internal\Service\Activity\ReadableExpressionContextFactory;
use Bitrix\BizprocDesigner\Internal\Service\Activity\SettingsAccess;
use Bitrix\BizprocDesigner\Internal\Service\Activity\SettingsControlsBuilder;
use Bitrix\BizprocDesigner\Internal\Service\NodeFilter\NodeFilterMetadataReader;
use Bitrix\BizprocDesigner\Internal\Trait\ActivitySettingsDecoder;
use Bitrix\BizprocDesigner\Public\Command;
use Bitrix\Main\Engine\ActionFilter\Attribute\Rule\CloseSession;
use Bitrix\Main\Engine\JsonController;
use Bitrix\Main\Loader;
use Bitrix\Bizproc\Api\Enum\ErrorMessage;

class Activity extends JsonController
{
	use ActivitySettingsDecoder;

	private ?TemplateAccessService $accessService = null;
	private ?SettingsAccess $settingsAccess = null;

	private ?ReadableExpressionContextFactory $readableExpressionContextFactory = null;

	private ?NodeSettingsAccess $nodeSettingsAccess = null;

	/** The grant the current settings form was admitted by, for the gate of the own document of its node. */
	private ?NodeSettingsGrant $nodeDocumentGrant = null;

	protected function init()
	{
		parent::init();
		Loader::requireModule('bizproc');
	}

	/**
	 * One instance per request, shared by every scheme it converts: each names its own declarations and its
	 * own steps, while the descriptors they have in common are described once.
	 */
	private function readableExpressionContextFactory(): ReadableExpressionContextFactory
	{
		return $this->readableExpressionContextFactory ??= new ReadableExpressionContextFactory();
	}

	/** One instance per request, so the template row and the rights are read once for all its operations. */
	protected function nodeSettingsAccess(): NodeSettingsAccess
	{
		return $this->nodeSettingsAccess ??= new NodeSettingsAccess();
	}

	/**
	 * The fork of a node settings operation by its template: null means refused and the error is set, a
	 * decision without a grant means the operation runs its existing code.
	 *
	 * @param string[] $activityTypes Activities the operation configures: the template right admits only those
	 *   of the Nodes catalog.
	 */
	private function decideNodeSettingsAccess(
		int $templateId,
		array $documentType,
		int $userId,
		NodeSettingsAccessMode $mode,
		array $activityTypes = [],
	): ?NodeSettingsDecision
	{
		$decision = $this->nodeSettingsAccess()->decide($templateId, $documentType, $userId, $mode, $activityTypes);
		if ($decision->refused)
		{
			$this->errorCollection->setError(ErrorMessage::ACCESS_DENIED->getCodedError());

			return null;
		}

		if ($decision->grant !== null)
		{
			$this->readableExpressionContextFactory()->useGrant($decision->grant, $documentType);
		}

		return $decision;
	}

	#[CloseSession]
	public function getNodeFilterMetadataAction(
		string $activityType,
		array $documentType = [],
		bool $onlyDynamicEntities = false,
		bool $includeRelatedEntityTypes = false,
		?string $contextActivityType = null,
		int $templateId = 0,
		int $draftId = 0,
		array $authoringDocumentType = [],
		string $contextKey = '',
	): ?array
	{
		$user = new \CBPWorkflowTemplateUser(\CBPWorkflowTemplateUser::CurrentUser);
		$decision = $this->decideNodeSettingsAccess(
			$templateId,
			$documentType,
			(int)$user->getId(),
			NodeSettingsAccessMode::NodeDocument,
		);
		if ($decision === null)
		{
			return null;
		}

		if ($this->authorizeSettingsContext(
			$templateId, $draftId, $authoringDocumentType, $documentType, (int)$user->getId(), $decision->grant,
		) === null)
		{
			return null;
		}

		return $this->buildNodeFilterMetadata(
			$activityType,
			$documentType,
			$onlyDynamicEntities,
			$includeRelatedEntityTypes,
			$contextActivityType,
			$contextKey,
		);
	}

	/** Builds metadata after the calling read route has authorized its document context. */
	public function buildNodeFilterMetadata(
		string $activityType,
		array $documentType,
		bool $onlyDynamicEntities,
		bool $includeRelatedEntityTypes,
		?string $contextActivityType,
		string $contextKey = '',
	): ?array
	{
		$metadata = (new NodeFilterMetadataReader())->read(
			$activityType,
			$documentType,
			$onlyDynamicEntities,
			$includeRelatedEntityTypes,
			$contextActivityType,
			$contextKey,
		);
		if ($metadata === null)
		{
			$this->errorCollection->setError(ErrorMessage::ACTIVITY_NOT_FOUND->getError());

			return null;
		}

		return $metadata;
	}

	public function getSettingsControlsAction(
		array $documentType,
		array $activity,
		array $workflow = [],
		array $options = [],
	): ?array
	{
		$user = new \CBPWorkflowTemplateUser(\CBPWorkflowTemplateUser::CurrentUser);
		$decision = $this->decideNodeSettingsAccess(
			(int)($options['templateId'] ?? 0),
			$documentType,
			(int)$user->getId(),
			NodeSettingsAccessMode::NodeDocument,
			[is_string($activity['Type'] ?? null) ? $activity['Type'] : ''],
		);
		if ($decision === null)
		{
			return null;
		}

		$trustedDocumentType = $this->authorizeSettingsContext(
			(int)($options['templateId'] ?? 0),
			(int)($options['draftId'] ?? 0),
			is_array($options['authoringDocumentType'] ?? null) ? $options['authoringDocumentType'] : [],
			$documentType,
			(int)$user->getId(),
			$decision->grant,
		);
		if ($trustedDocumentType === null)
		{
			return null;
		}

		$activityName = (string)($activity['Name'] ?? '');

		$this->nodeDocumentGrant = $decision->grant;
		$result = $this->settingsControlsBuilder((int)$user->getId())->build(
			$documentType,
			$activity,
			$workflow,
			$options,
			fn(): array => $this->loadTrustedProjectContext(
				$options,
				$activityName,
				$trustedDocumentType,
				(int)$user->getId(),
			),
		);

		if ($decision->grant !== null && is_array($result['controls'] ?? null))
		{
			$result['controls'] = $this->withDocumentTypeSelectorTemplate(
				$result['controls'],
				(int)$options['templateId'],
			);
		}

		return $result;
	}

	protected function settingsControlsBuilder(int $userId): SettingsControlsBuilder
	{
		return new SettingsControlsBuilder($userId, $this->canDiscloseNodeDocumentFields(...));
	}

	/**
	 * The gate the fields of the own document of a node are disclosed by: the grant of the template when
	 * the operation was admitted by it, otherwise the right to author workflows on that document type.
	 */
	private function canDiscloseNodeDocumentFields(int $userId, array $nodeDocumentType): bool
	{
		return $this->nodeDocumentGrant !== null
			? $this->nodeDocumentGrant->allowsForeignDocumentType($nodeDocumentType)
			: $this->canCreateWorkflowOnDocumentType($userId, $nodeDocumentType)
		;
	}

	public function saveSettingsAction(): ?array
	{
		$user = new \CBPWorkflowTemplateUser(\CBPWorkflowTemplateUser::CurrentUser);

		$json = $this->getRequest()->getJsonList();
		$currentRequest = $json->toArray();
		$documentType = (array)($currentRequest['documentType'] ?? []);
		$decision = $this->decideNodeSettingsAccess(
			(int)($currentRequest['templateId'] ?? 0),
			$documentType,
			(int)$user->getId(),
			NodeSettingsAccessMode::Strict,
			[is_string($currentRequest['activityType'] ?? null) ? $currentRequest['activityType'] : ''],
		);
		if ($decision === null)
		{
			return null;
		}

		if ($this->authorizeSettingsContext(
			(int)($currentRequest['templateId'] ?? 0),
			(int)($currentRequest['draftId'] ?? 0),
			is_array($currentRequest['authoringDocumentType'] ?? null)
				? $currentRequest['authoringDocumentType']
				: [],
			$documentType,
			(int)$user->getId(),
			$decision->grant,
		) === null)
		{
			return null;
		}

		$activityName = (string)($currentRequest['id'] ?? $currentRequest['activity_id'] ?? '');
		$isActivated = $currentRequest['activated'] ?? 'Y';

		[
			'template' => $workflowTemplate,
			'parameters' => $workflowParameters,
			'variables' => $workflowVariables,
			'constants' => $workflowConstants,
			'properties' => $activityProperties,
		] = $this->decodeActivitySettings($currentRequest, $documentType);

		/** @var Command\Activity\Settings\SaveCommandResult $result */
		$result =
			(new Command\Activity\Settings\SaveCommand(
				new Command\Activity\Settings\SaveCommandDto(
					activity: new Command\Activity\Settings\SaveCommandActivityDto(
						type: (string)($currentRequest['activityType'] ?? ''),
						name: $activityName,
						properties: $activityProperties,
						title: \CBPHelper::stringify($activityProperties['title'] ?? ''),
						editorComment: \CBPHelper::stringify($currentRequest['activity_editor_comment'] ?? ''),
						isActivated: ($isActivated === 'Y'),
					),
					documentType: $documentType,
					template: $workflowTemplate,
					variables: $workflowVariables,
					parameters: $workflowParameters,
					constants: $workflowConstants,
				),
				// The schema is the one the save produced, and the document type is the argument authorized
				// above, so the labels of the signature are read under the very access this request checked.
				fn(array $schema, array $type) => $this->readableExpressionContextFactory()
					->createForAuthorizedActivitySchema($schema, $type, $activityName),
			))
				->run()
		;

		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		return $result->getSettings()?->toArray();
	}

	/** A document type the CreateWorkflow provider cannot answer for is refused, not waved through. */
	protected function canCreateWorkflowOnDocumentType(int $userId, array $documentType): bool
	{
		try
		{
			return (bool)\CBPDocument::CanUserOperateDocumentType(
				\CBPCanUserOperateOperation::CreateWorkflow,
				$userId,
				$documentType,
			);
		}
		catch (\Throwable)
		{
			return false;
		}
	}

	/**
	 * The document type selector asks its provider with the template of the editor, so that the types are
	 * listed by the right on the template.
	 *
	 * @param ActivityControlDto[] $controls
	 * @return ActivityControlDto[]
	 */
	private function withDocumentTypeSelectorTemplate(array $controls, int $templateId): array
	{
		return array_map(
			static function (ActivityControlDto $control) use ($templateId): ActivityControlDto
			{
				$data = $control->toArray();
				$property = $data['property'];
				if (($property['Type'] ?? null) !== FieldType::DOCUMENT_TYPE)
				{
					return $control;
				}

				$settings = is_array($property['Settings'] ?? null) ? $property['Settings'] : [];
				$entity = is_array($settings['entity'] ?? null) ? $settings['entity'] : [];
				$entityOptions = is_array($entity['options'] ?? null) ? $entity['options'] : [];
				if ($entityOptions === [])
				{
					$entityOptions = is_array($property['Options'] ?? null) ? $property['Options'] : [];
				}

				$entity['options'] = array_merge($entityOptions, ['templateId' => $templateId]);
				$settings['entity'] = $entity;
				$property['Settings'] = $settings;

				return new ActivityControlDto($property, $data['value'], $data['meta'] ?? []);
			},
			$controls,
		);
	}

	protected function accessService(): TemplateAccessService
	{
		return $this->accessService ??= new TemplateAccessService();
	}

	protected function settingsAccess(): SettingsAccess
	{
		return $this->settingsAccess ??= new SettingsAccess();
	}

	private function authorizeSettingsContext(
		int $templateId,
		int $draftId,
		array $authoringDocumentType,
		array $documentType,
		int $userId,
		?NodeSettingsGrant $grant = null,
	): ?array
	{
		if ($grant === null && $draftId === 0 && $authoringDocumentType === [])
		{
			if (!$this->canCreateWorkflowOnDocumentType($userId, $documentType))
			{
				$this->addError(ErrorMessage::ACCESS_DENIED->getCodedError());

				return null;
			}

			return $documentType;
		}

		if ($templateId === 0 && $authoringDocumentType === [])
		{
			$authoringDocumentType = $documentType;
		}

		if ($grant !== null && $draftId === 0 && $authoringDocumentType === [])
		{
			return $grant->getDocumentType();
		}

		if ($grant !== null && $authoringDocumentType === [])
		{
			$metadata = $this->loadTemplateMetadata($templateId);
			$authoringDocumentType = is_array($metadata)
				? [$metadata['MODULE_ID'], $metadata['ENTITY'], $metadata['DOCUMENT_TYPE']]
				: [];
		}

		$access = $this->settingsAccess()->authorize($templateId, $userId, $authoringDocumentType, $draftId);
		if (!$access->isSuccess())
		{
			$this->addErrors($access->getErrors());

			return null;
		}

		$trustedDocumentType = $access->getData()['documentType'];
		if (
			$grant === null
			&& !$this->canCreateWorkflowOnDocumentType($userId, $documentType)
		)
		{
			$this->addError(ErrorMessage::ACCESS_DENIED->getCodedError());

			return null;
		}

		return $trustedDocumentType;
	}

	private function loadTrustedProjectContext(
		array $options,
		string $activityName,
		array $documentType,
		int $userId,
	): array
	{
		$emptyContext = [
			'properties' => [],
			'constants' => [],
		];
		$templateId = (int)($options['templateId'] ?? 0);
		if ($templateId <= 0 || $activityName === '')
		{
			return $emptyContext;
		}

		$templateData = $this->loadTrustedTemplateData(
			$templateId,
			(int)($options['draftId'] ?? 0),
			$documentType,
			$userId,
		);
		$template = $templateData['TEMPLATE'] ?? null;
		if (!is_array($template))
		{
			return $emptyContext;
		}

		$activity = \CBPWorkflowTemplateLoader::findActivityByName($template, $activityName);
		if (!is_array($activity))
		{
			try
			{
				$activity = (new TemplateBlockEditService())->findInnerActivity($template, $activityName);
			}
			catch (\Bitrix\Main\ArgumentException)
			{
				return $emptyContext;
			}
		}
		if (!is_array($activity))
		{
			return $emptyContext;
		}

		return [
			'properties' => is_array($activity['Properties'] ?? null) ? $activity['Properties'] : [],
			'constants' => is_array($templateData['CONSTANTS'] ?? null) ? $templateData['CONSTANTS'] : [],
		];
	}

	private function loadTrustedTemplateData(int $templateId, int $draftId, array $documentType, int $userId): array
	{
		if (!$this->accessService()->canEdit($templateId, $userId, $documentType))
		{
			return [];
		}

		if ($draftId > 0)
		{
			$metadata = $this->loadTemplateMetadata($templateId);
			if (!is_array($metadata) || !$this->isSameDocumentType($metadata, $documentType))
			{
				return [];
			}

			$templateData = $this->loadDraftTemplateData($templateId, $draftId);
			if ($templateData !== [])
			{
				return $templateData;
			}
		}

		$row = WorkflowTemplateTable::query()
			->where('ID', $templateId)
			->whereNull('SYSTEM_CODE')
			->setSelect(['MODULE_ID', 'ENTITY', 'DOCUMENT_TYPE', 'TEMPLATE', 'CONSTANTS'])
			->setLimit(1)
			->fetch()
		;

		if (!is_array($row) || !$this->isSameDocumentType($row, $documentType))
		{
			return [];
		}

		return $row;
	}

	private function loadTemplateMetadata(int $templateId): array|false
	{
		return WorkflowTemplateTable::query()
			->where('ID', $templateId)
			->whereNull('SYSTEM_CODE')
			->setSelect(['MODULE_ID', 'ENTITY', 'DOCUMENT_TYPE'])
			->setLimit(1)
			->fetch()
		;
	}

	private function loadDraftTemplateData(int $templateId, int $draftId): array
	{
		if ($draftId <= 0)
		{
			return [];
		}

		$row = WorkflowTemplateDraftTable::query()
			->where('ID', $draftId)
			->where('TEMPLATE_ID', $templateId)
			->setSelect(['TEMPLATE_DATA'])
			->setLimit(1)
			->fetch()
		;

		return is_array($row['TEMPLATE_DATA'] ?? null) ? $row['TEMPLATE_DATA'] : [];
	}

	private function isSameDocumentType(array $templateRow, array $documentType): bool
	{
		return (string)($templateRow['MODULE_ID'] ?? '') === (string)($documentType[0] ?? '')
			&& (string)($templateRow['ENTITY'] ?? '') === (string)($documentType[1] ?? '')
			&& (string)($templateRow['DOCUMENT_TYPE'] ?? '') === (string)($documentType[2] ?? '')
		;
	}
}
