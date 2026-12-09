<?php

namespace Bitrix\Bizproc\Controller;

use Bitrix\Main\Engine\Response\Component;
use Bitrix\Main\Engine\Response\HtmlContent;
use Bitrix\Main\Error;
use Bitrix\Main\Localization\Loc;
use Bitrix\Bizproc;
use Bitrix\Bizproc\Internal\Service\WorkflowTemplate\ManualStartAccessService;
use Bitrix\Bizproc\Starter\Dto\ContextDto;
use Bitrix\Bizproc\Starter\Enum\ManualStartSurface;

class FieldType extends Base
{
	private const PRINTABLE_FIELD_TYPES = [
		'UF:iblock_element' => true,
		'E:EList' => true,
	];

	protected function inputAndAccessCheck(
		array &$documentType,
		array &$type,
		int $operation = \CBPCanUserOperateOperation::ViewWorkflow,
		?array $documentId = null,
		int $editorTemplateId = 0,
	): bool
	{
		$operationParameters = [];

		if (isset($documentType[3]))
		{
			$operationParameters['DocumentCategoryId'] = $documentType[3];
		}

		$documentType = \CBPHelper::ParseDocumentId($documentType);
		$type = Bizproc\FieldType::normalizeProperty($type);

		$user = $this->getCurrentUser();

		if ($user->isAdmin())
		{
			return true;
		}

		if ($operation === \CBPCanUserOperateOperation::StartWorkflow && is_array($documentId))
		{
			$documentId = \CBPHelper::parseDocumentId($documentId);
			$hasAccess = \CBPDocument::canUserOperateDocument(
				$operation,
				$user->getId(),
				$documentId,
				$operationParameters,
			);
		}
		else
		{
			$operationParameters['EditorTemplateId'] = $editorTemplateId;
			$hasAccess = \CBPDocument::canUserOperateDocumentType(
				$operation,
				$user->getId(),
				$documentType,
				$operationParameters,
			);
		}

		if (!$hasAccess)
		{
			$this->addError(new Error(Loc::getMessage('BIZPROC_ACCESS_DENIED')));

			return false;
		}

		return true;
	}

	/**
	 * Decides the start form fields of a node template once per request by the manual start policy;
	 * null when the policy does not apply and the former right decides every field.
	 */
	private function decideStartFormAccessByPolicy(array $documentType, array $documentId, int $templateId): ?bool
	{
		$documentType = \CBPHelper::parseDocumentId($documentType);
		$policy = new ManualStartAccessService();
		$context = ContextDto::manualWebEntry('bizproc', ManualStartSurface::StartForm);

		if (!$policy->isPolicyApplied($templateId, $documentType, $context))
		{
			return null;
		}

		$canStart = $policy->canStart(
			(int)$this->getCurrentUser()->getId(),
			$templateId,
			$documentType,
			\CBPHelper::parseDocumentId($documentId),
			['WorkflowTemplateId' => $templateId],
		);

		if (!$canStart)
		{
			$this->addError(new Error(Loc::getMessage('BIZPROC_ACCESS_DENIED')));
		}

		return $canStart;
	}

	private function normalizeInput(array &$documentType, array &$type): void
	{
		$documentType = \CBPHelper::ParseDocumentId($documentType);
		$type = Bizproc\FieldType::normalizeProperty($type);
	}

	//TODO: useful?
	private function renderControlOptionsAction(
		array $documentType,
		array $type,
		array $params,
		int $editorTemplateId = 0,
	)
	{
		if (!$this->inputAndAccessCheck($documentType, $type, editorTemplateId: $editorTemplateId))
		{
			return null;
		}

		$params = (new Bizproc\Validator($params))
			->validateRequire('Func')
			->validateEnum('Func', [
				'BPRIASwitchSubTypeControl',
				'BWFVCSwitchSubTypeControl',
				'WFSSwitchSubTypeControlC',
				'WFSSwitchSubTypeControlV',
				'WFSSwitchSubTypeControlP',
			])
			->setDefault('Value', '')
			->getPureValues()
		;

		$runtime = \CBPRuntime::GetRuntime();
		$runtime->StartRuntime();
		$documentService = $runtime->GetService("DocumentService");

		return $documentService->GetFieldInputControlOptions(
			$documentType,
			$type,
			$params['Func'],
			$params['Value'],
		);
	}

	public function renderControlCollectionAction(): ?HtmlContent
	{
		$createInternalError = static fn ($reason) => new Error('', 0, ['reason' => $reason]);

		if (!$this->request->isJson())
		{
			// Should add some error message?
			$this->addError(
				$createInternalError('Wrong request format. Expected json in request body.'),
			);

			return null;
		}

		$documentType = $this->request->getJsonList()->get('documentType');
		if (is_string($documentType) && str_contains($documentType, '.'))
		{
			$documentType = \CBPDocument::unSignDocumentType($documentType);
		}

		$controlsData = $this->request->getJsonList()->get('controlsData');
		$editorTemplateId = (int)$this->request->getJsonList()->get('editorTemplateId');

		$accessCheckOperation = \CBPCanUserOperateOperation::ViewWorkflow;

		$context = $this->request->getJsonList()->get('context') ?? [];
		$documentId = null;
		if (isset($context['signedDocumentId']))
		{
			$documentId = \CBPDocument::unSignDocumentType($context['signedDocumentId']);
			if ($documentId && isset($context['isStartWorkflow']) && $context['isStartWorkflow'] === true)
			{
				$accessCheckOperation = \CBPCanUserOperateOperation::StartWorkflow;
			}
		}

		if (!is_array($documentType))
		{
			$this->addError(
				$createInternalError('Wrong request format. Expected documentType in request json body.'),
			);
		}
		if (!is_array($controlsData))
		{
			$this->addError(
				$createInternalError('Wrong request format. Expected controlsData in request json body.'),
			);
		}
		$renderer = new Bizproc\Controller\Response\RenderControlCollectionContent();

		$templateId = (int)($context['templateId'] ?? 0);
		$policyAccess =
			$accessCheckOperation === \CBPCanUserOperateOperation::StartWorkflow
			&& is_array($documentType)
			&& $templateId > 0
				? $this->decideStartFormAccessByPolicy($documentType, $documentId, $templateId)
				: null
		;

		foreach ($controlsData as $data)
		{
			if (!is_array($data['property'] ?? null) || !is_array($data['params'] ?? null))
			{
				continue;
			}

			if ($policyAccess === null)
			{
				$hasAccess = $this->inputAndAccessCheck(
					$documentType,
					$data['property'],
					$accessCheckOperation,
					$documentId,
					$editorTemplateId,
				);
			}
			else
			{
				$this->normalizeInput($documentType, $data['property']);
				$hasAccess = $policyAccess;
			}

			if ($hasAccess)
			{
				$property = $this->normalizeProperty($data['property']);

				$params = (new Bizproc\Validator($data['params']))
					->validateRequire('Field')
					->validateArray('Field', Bizproc\Validator::TYPE_STRING)
					->setPureValue('Value')
					->setDefault('Value', '')
					->validateRequire('Als')
					->validateNumeric('Als')
					->validateEnum('RenderMode', ['public', 'designer', ''])
					->setDefault('RenderMode', '')
					->getPureValues()
				;

				$renderer->addProperty($documentType, $property, $params);
			}
		}

		return new HtmlContent($renderer);
	}

	public function renderControlAction(
		array $documentType,
		array $property,
		array $params,
		int $editorTemplateId = 0,
	)
	{
		if (!$this->inputAndAccessCheck($documentType, $property, editorTemplateId: $editorTemplateId))
		{
			return null;
		}

		$params = (new Bizproc\Validator($params))
			->validateRequire('Field')
			->validateArray('Field', Bizproc\Validator::TYPE_STRING)
			->setPureValue('Value')
			->setDefault('Value', '')
			->validateRequire('Als')
			->validateNumeric('Als')
			->validateEnum('RenderMode', ['public', 'designer', ''])
			->setDefault('RenderMode', '')
			->getPureValues()
		;

		$property = $this->normalizeProperty($property);

		return new HtmlContent(new Response\RenderControlContent($documentType, $property, $params));
	}

	public function getMailConfirmFormAction(): Component
	{
		return new Component('bitrix:main.mail.confirm', '', []);
	}

	public function formatValuePrintableAction(
		array $documentType,
		array $property,
		mixed $value = null,
		int $editorTemplateId = 0,
	): ?array
	{
		if (!$this->inputAndAccessCheck($documentType, $property, editorTemplateId: $editorTemplateId))
		{
			return null;
		}

		$runtime = \CBPRuntime::GetRuntime();
		$runtime->StartRuntime();
		$documentService = $runtime->GetService('DocumentService');

		$property = $this->getPrintablePropertyFromDocumentFields($documentService, $documentType, $property);
		if ($property === null)
		{
			return null;
		}

		if ($this->isEmptyPrintableValue($value))
		{
			return ['label' => ''];
		}

		try
		{
			$label = $documentService->getFieldInputValuePrintable($documentType, $property, $value);
		}
		catch (\Throwable)
		{
			$label = $this->getPrintableFallback($value);
		}

		return ['label' => $label !== '' ? (string)$label : $this->getPrintableFallback($value)];
	}

	private function getPrintablePropertyFromDocumentFields(
		\CBPDocumentService $documentService,
		array $documentType,
		array $requestedProperty,
	): ?array
	{
		$requestedProperty = Bizproc\FieldType::normalizeProperty($requestedProperty);
		if (!isset(self::PRINTABLE_FIELD_TYPES[$requestedProperty['Type']]))
		{
			$this->addError(new Error('Unsupported field type.'));

			return null;
		}

		$fieldId = (string)$requestedProperty['Id'];
		if ($fieldId === '')
		{
			$this->addError(new Error('Field id is required.'));

			return null;
		}

		$documentFields = $documentService->getDocumentFields($documentType);
		if (!is_array($documentFields) || !isset($documentFields[$fieldId]) || !is_array($documentFields[$fieldId]))
		{
			$this->addError(new Error('Field is not available for the document type.'));

			return null;
		}

		$property = $documentFields[$fieldId];
		$property['Id'] ??= $fieldId;
		$property = Bizproc\FieldType::normalizeProperty($property);

		if (
			$property['Type'] !== $requestedProperty['Type']
			|| !isset(self::PRINTABLE_FIELD_TYPES[$property['Type']])
		)
		{
			$this->addError(new Error('Field type does not match document metadata.'));

			return null;
		}

		return $this->normalizeProperty($property);
	}

	private function normalizeProperty(array $property): array
	{
		if (
			isset($property['OptionsSort']) && is_array($property['OptionsSort'])
			&& isset($property['Options'])
			&& is_array($property['Options'])
			&& count($property['OptionsSort']) === count($property['Options'])
		)
		{
			$sortedOptions = [];
			$sortSuccess = true;
			foreach ($property['OptionsSort'] as $optionKey)
			{
				if (!isset($property['Options'][$optionKey]))
				{
					$sortSuccess = false;

					break;
				}
				$sortedOptions[$optionKey] = $property['Options'][$optionKey];
			}
			if ($sortSuccess)
			{
				$property['Options'] = $sortedOptions;
			}
		}

		return $property;
	}

	private function isEmptyPrintableValue(mixed $value): bool
	{
		return $value === null || $value === '' || $value === [];
	}

	private function getPrintableFallback(mixed $value): string
	{
		if (is_scalar($value))
		{
			return (string)$value;
		}

		if (is_array($value))
		{
			$items = [];
			foreach ($value as $item)
			{
				if (is_scalar($item) && (string)$item !== '')
				{
					$items[] = (string)$item;
				}
			}

			return implode(', ', $items);
		}

		return '';
	}
}
