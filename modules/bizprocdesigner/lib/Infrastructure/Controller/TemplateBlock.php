<?php

declare(strict_types=1);

namespace Bitrix\BizprocDesigner\Infrastructure\Controller;

use Bitrix\Bizproc\Api\Enum\ErrorMessage;
use Bitrix\Bizproc\Public\Provider\DataViewProvider;
use Bitrix\Bizproc\Public\Service\TemplateAccessService;
use Bitrix\Bizproc\Public\Service\TemplateBlock\TemplateBlockEditService;
use Bitrix\Bizproc\Public\Service\TemplateBlock\TemplateBlockWriteService;
use Bitrix\Bizproc\Workflow\Template\Converter\NodesToTemplate;
use Bitrix\Bizproc\Workflow\Template\Entity\WorkflowTemplateTable;
use Bitrix\Bizproc\Workflow\Template\WorkflowTemplateDraftTable;
use Bitrix\BizprocDesigner\Internal\Config\Feature;
use Bitrix\BizprocDesigner\Internal\Service\TemplateEditAccess;
use Bitrix\BizprocDesigner\Internal\Service\WorkflowTemplate\EffectiveTemplateSnapshot;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\Engine\ActionFilter;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Engine\JsonController;
use Bitrix\Main\Loader;
use Bitrix\Main\Result;

class TemplateBlock extends JsonController
{
	private ?TemplateAccessService $accessService = null;
	private ?DataViewProvider $dataViewProvider = null;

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
			'prepareCollapse' => $postOnly,
			'prepareExpand' => $postOnly,
			'reserveId' => $postOnly,
			'checkTransition' => $postOnly,
			'extractInputDefault' => $postOnly,
		];
	}

	public function extractInputDefaultAction(
		int $templateId,
		string $documentTypeSigned,
		array $property,
		string $fieldName,
		array $formData,
	): ?array
	{
		$documentType = \CBPDocument::unSignDocumentType($documentTypeSigned);
		if (
			$templateId < 0
			|| !is_array($documentType) || !array_is_list($documentType) || count($documentType) !== 3
			|| array_filter($documentType, static fn($part) => !is_string($part) || $part === '') !== []
			|| !in_array($property['Type'] ?? null, ['date', 'datetime'], true)
			|| !preg_match('/\A[A-Za-z0-9_]+\z/D', $fieldName)
		)
		{
			$this->addInputDefaultError($fieldName);

			return null;
		}
		if (!$this->authorize($templateId, $documentTypeSigned))
		{
			return null;
		}

		// Only the native date type extracts the full form, including its timezone and expression companions.
		$property = \Bitrix\Bizproc\FieldType::normalizeProperty([
			'Type' => $property['Type'], 'Multiple' => $property['Multiple'] ?? false, 'Required' => false,
		]);
		if (!$this->hasInputDefaultFormShape($property, $fieldName, $formData))
		{
			$this->addInputDefaultError($fieldName);

			return null;
		}
		$errors = [];
		try
		{
			$runtime = \CBPRuntime::getRuntime();
			$runtime->startRuntime();
			$value = $runtime->getDocumentService()->getFieldInputValue(
				$documentType, $property, $fieldName, $formData, $errors,
			);
		}
		catch (\Exception | \ValueError | \TypeError)
		{
			$this->addInputDefaultError($fieldName);

			return null;
		}
		if ($errors !== [])
		{
			$this->addInputDefaultError($fieldName);

			return null;
		}

		return ['value' => $value];
	}

	private function hasInputDefaultFormShape(array $property, string $fieldName, array $formData): bool
	{
		foreach ([$fieldName, $fieldName . '_text', 'tz_' . $fieldName] as $name)
		{
			if (!array_key_exists($name, $formData) || is_string($formData[$name]))
			{
				continue;
			}
			$value = $formData[$name];
			if (
				!$property['Multiple'] || $name === $fieldName . '_text'
				|| !is_array($value) || !array_is_list($value)
				|| array_filter($value, static fn($item) => !is_string($item)) !== []
			)
			{
				return false;
			}
		}

		return true;
	}

	private function addInputDefaultError(string $fieldName): void
	{
		$this->addError(ErrorMessage::INVALID_PARAM_ARG->getCodedError([
			'#PARAM#' => 'inputDefault', '#VALUE#' => '',
		], ['parameter' => $fieldName]));
	}

	public function reserveIdAction(
		int $templateId,
		string $documentTypeSigned,
		string $definitionId,
		string $family,
	): ?array
	{
		if (!$this->authorizeSavedTemplate($templateId, $documentTypeSigned))
		{
			return null;
		}
		if ($definitionId === '' || !in_array($family, ['In', 'Out', 'i', 'o'], true))
		{
			$this->addError(ErrorMessage::INVALID_PARAM_ARG->getCodedError([
				'#PARAM#' => $definitionId === '' ? 'definitionId' : 'family',
				'#VALUE#' => $definitionId === '' ? '' : $family,
			]));

			return null;
		}

		return $this->answer((new TemplateBlockWriteService())->reserveId($templateId, $definitionId, $family));
	}

	public function checkTransitionAction(
		int $templateId,
		string $documentTypeSigned,
		array $blocks,
		array $connections,
		array $templateBlocks,
	): ?array
	{
		if (!$this->authorizeSavedTemplate($templateId, $documentTypeSigned))
		{
			return null;
		}

		$templateRow = WorkflowTemplateTable::getByPrimary($templateId)->fetch();
		if (!$templateRow)
		{
			$this->addError(ErrorMessage::ACCESS_DENIED->getCodedError());

			return null;
		}
		$draftRow = WorkflowTemplateDraftTable::getLatestDraftWithDataByTemplateId($templateId);
		$oldTemplate = EffectiveTemplateSnapshot::fromSavedFields($templateRow, $draftRow, [])->getTemplate();
		try
		{
			$candidate = (new NodesToTemplate(
				$blocks,
				$connections,
				$templateBlocks,
				purpose: 'structuralDraft',
			))->convert();
		}
		catch (\CBPWorkflowTemplateValidationException $exception)
		{
			return ['issues' => $this->validationIssues($exception->getErrors())];
		}
		catch (ArgumentException $exception)
		{
			// A malformed definition stays a malformed argument, as in Diagram::convertDiagramData().
			if (
				method_exists($exception, 'getErrors')
				&& !in_array('TemplateBlockDefinition', array_column($exception->getErrors(), 'code'), true)
			)
			{
				return ['issues' => $this->validationIssues($exception->getErrors())];
			}
			$this->addError(ErrorMessage::INVALID_PARAM_ARG->getCodedError([
				'#PARAM#' => 'templateBlocks',
				'#VALUE#' => '',
			]));

			return null;
		}

		$result = (new TemplateBlockEditService())->checkTransition($oldTemplate, $candidate);
		$data = $result->getData();
		if (array_key_exists('issues', $data))
		{
			return ['issues' => $data['issues']];
		}

		return $this->answer($result);
	}

	public function prepareCollapseAction(
		int $templateId,
		string $documentTypeSigned,
		array $blocks,
		array $connections,
		array $templateBlocks,
		array $selectedIds,
		string $title,
	): ?array
	{
		if (!$this->authorize($templateId, $documentTypeSigned))
		{
			return null;
		}
		// The owners of the views of the template are read once for the whole selection, and only when the
		// analysis gets as far as asking.
		$owners = null;
		$service = new TemplateBlockEditService(
			function (string $activityName) use ($templateId, &$owners): bool {
				if ($templateId <= 0)
				{
					return false;
				}
				$owners ??= array_fill_keys($this->getDataViewOwnerNames($templateId), true);

				return isset($owners[$activityName]);
			},
		);

		return $this->answer($service->prepareCollapse($blocks, $connections, $templateBlocks, $selectedIds, $title));
	}

	public function prepareExpandAction(
		int $templateId,
		string $documentTypeSigned,
		array $blocks,
		array $connections,
		array $templateBlocks,
		string $usageId,
	): ?array
	{
		if (!$this->authorize($templateId, $documentTypeSigned))
		{
			return null;
		}

		$storedFields = $templateId > 0 ? WorkflowTemplateTable::getByPrimary($templateId)->fetch() : [];
		if ($storedFields === false)
		{
			$this->addError(ErrorMessage::ACCESS_DENIED->getCodedError());

			return null;
		}
		$documentType = $templateId > 0
			? [$storedFields['MODULE_ID'], $storedFields['ENTITY'], $storedFields['DOCUMENT_TYPE']]
			: \CBPDocument::unSignDocumentType($documentTypeSigned);
		try
		{
			$native = (new NodesToTemplate(
				$blocks,
				$connections,
				$templateBlocks,
				purpose: 'structuralDraft',
			))->convert();
		}
		catch (ArgumentException $exception)
		{
			if (method_exists($exception, 'getErrors'))
			{
				foreach ($exception->getErrors() as $error)
				{
					$this->addError(new \Bitrix\Main\Error(
						$error['message'], $error['code'] ?? 0, $error['customData'] ?? $error,
					));
				}
			}
			else
			{
				$this->addError(ErrorMessage::INVALID_PARAM_ARG->getCodedError([
					'#PARAM#' => 'templateBlocks', '#VALUE#' => '',
				]));
			}

			return null;
		}
		$service = new TemplateBlockEditService(
			documentType: $documentType,
			valueService: (new TemplateBlockWriteService())->createValueService(
				$templateId, $native, ['DOCUMENT_TYPE' => $documentType],
			),
			purpose: 'publication',
		);

		return $this->answer($service->prepareExpand(
			$blocks, $connections, $templateBlocks, $usageId,
		));
	}

	private function authorizeSavedTemplate(int $templateId, string $documentTypeSigned): bool
	{
		if ($templateId <= 0)
		{
			$this->addError(ErrorMessage::INVALID_PARAM_ARG->getCodedError([
				'#PARAM#' => 'templateId',
				'#VALUE#' => (string)$templateId,
			]));

			return false;
		}

		return $this->authorize($templateId, $documentTypeSigned, false);
	}

	private function authorize(int $templateId, string $documentTypeSigned, bool $checkSignedType = true): bool
	{
		if (!Feature::instance()->isTemplateBlocksAvailable())
		{
			$this->addError(ErrorMessage::FEATURE_DISABLED->getCodedError());

			return false;
		}
		$userId = (int)CurrentUser::get()->getId();
		$access = new TemplateEditAccess($this->accessService());
		if ($templateId > 0)
		{
			$template = $access->resolve($templateId);
			if ($template === null || !$access->canEdit($template, $userId))
			{
				$this->addError(ErrorMessage::ACCESS_DENIED->getCodedError());

				return false;
			}
			if ($checkSignedType && $documentTypeSigned !== '')
			{
				$signedType = \CBPDocument::unSignDocumentType($documentTypeSigned);
				if ($signedType !== $template->getDocumentComplexType())
				{
					$this->addError(ErrorMessage::ACCESS_DENIED->getCodedError());

					return false;
				}
			}

			return true;
		}
		$documentType = \CBPDocument::unSignDocumentType($documentTypeSigned);
		if (empty($documentType))
		{
			$this->addError(ErrorMessage::INVALID_PARAM_ARG->getCodedError([
				'#PARAM#' => 'documentTypeSigned', '#VALUE#' => '',
			]));

			return false;
		}
		if (!$this->accessService()->canCreate($userId, $documentType))
		{
			$this->addError(ErrorMessage::ACCESS_DENIED->getCodedError());

			return false;
		}

		return true;
	}

	protected function accessService(): TemplateAccessService
	{
		return $this->accessService ??= new TemplateAccessService();
	}

	/** @return list<string> */
	protected function getDataViewOwnerNames(int $templateId): array
	{
		$this->dataViewProvider ??= new DataViewProvider();

		return $this->dataViewProvider->getOwnerActivityNames($templateId);
	}

	private function validationIssues(array $errors): array
	{
		return array_map(
			static fn(array $error): array => ($error['customData'] ?? $error) + [
				'code' => $error['code'] ?? 0,
				'message' => $error['message'],
			],
			$errors,
		);
	}

	private function answer(Result $result): ?array
	{
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		return $result->getData();
	}
}
