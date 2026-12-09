<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Service\TestRun;

use Bitrix\Bizproc\Activity\BaseTrigger;
use Bitrix\Bizproc\Internal\Service\Document\DocumentEntityChecker;
use Bitrix\Bizproc\Public\Entity\Document\Workflow;
use Bitrix\Bizproc\Public\Service\TestRun\Dto\DocumentSource;

/**
 * Where the document of a test run comes from. A trigger declares it in its description by the key
 * {@see self::DESCRIPTION_KEY}: `['createActivity' => <code>, 'createFields' => string[],
 * 'documentSelector' => ['entityId' => string, 'options' => array], 'emptyDocumentOutputs' => bool]`;
 * a trigger of several document types puts such records into `['byDocumentType' => [<type joined by @> => <record>]]`,
 * and the record of the type replaces the top-level one whole. The hook of the trigger
 * {@see BaseTrigger::getTestRunDocumentDeclaration()} replaces the description whole unless it gives null.
 *
 * A create activity is taken only when its class has both methods of the contract; the check is by name, since
 * the activity lives in a module updated apart from bizproc. The optional third method
 * {@see self::VALUES_METHOD} gives the values of its inputs by the ID of a document.
 */
final class DocumentSourceResolver
{
	public const DESCRIPTION_KEY = 'TEST_RUN_DOCUMENT';

	private const CONTRACT_METHODS = ['getTestRunDocumentFields', 'parseTestRunDocumentValues'];
	private const VALUES_METHOD = 'getTestRunDocumentValues';

	/** @param \Closure(string): mixed $describeNode the description of an activity by its code */
	public function resolveForNode(array $node, array $documentType, \Closure $describeNode): DocumentSource
	{
		$type = (string)($node['Type'] ?? '');
		$triggerClass = $this->findTriggerClass($type);
		$declaration = ($triggerClass === null ? null : $triggerClass::getTestRunDocumentDeclaration($documentType))
			?? $describeNode($type)[self::DESCRIPTION_KEY]
			?? null
		;

		return $this->resolve($documentType, $declaration);
	}

	public function resolve(array $documentType, mixed $declaration): DocumentSource
	{
		$record = $this->selectRecord($documentType, $declaration);
		$emptyDocumentOutputs = ($record['emptyDocumentOutputs'] ?? null) === true;

		if (array_values($documentType) === Workflow::getComplexType())
		{
			return new DocumentSource(needsDocument: false, emptyDocumentOutputs: $emptyDocumentOutputs);
		}

		if ($record === null)
		{
			return new DocumentSource(needsDocument: true);
		}

		[$moduleId, $entity] = \CBPHelper::parseDocumentId($documentType);

		$selectorEntityId = $record['documentSelector']['entityId'] ?? null;
		$selectorEntityId = is_string($selectorEntityId) && $selectorEntityId !== '' ? $selectorEntityId : null;
		$selectorOptions = $record['documentSelector']['options'] ?? null;
		$createFieldNames = is_array($record['createFields'] ?? null) ? $record['createFields'] : null;
		$createActivityClass = $this->findCreateActivityClass($record['createActivity'] ?? null);

		$canCreate = ($createActivityClass !== null || $createFieldNames !== null)
			&& DocumentEntityChecker::isValid($moduleId, $entity)
			&& method_exists($entity, 'createTestDocument')
		;

		return new DocumentSource(
			needsDocument: true,
			canCreate: $canCreate,
			canSelect: $selectorEntityId !== null,
			createFieldNames: $canCreate ? array_values(array_filter($createFieldNames ?? [], 'is_string')) : [],
			selectorEntityId: $selectorEntityId,
			createActivityClass: $canCreate ? $createActivityClass : null,
			selectorOptions: $selectorEntityId !== null && is_array($selectorOptions) ? $selectorOptions : [],
			emptyDocumentOutputs: $emptyDocumentOutputs,
			createActivityTranslatesValues: $canCreate
				&& $createActivityClass !== null
				&& method_exists($createActivityClass, self::VALUES_METHOD)
			,
		);
	}

	private function selectRecord(array $documentType, mixed $declaration): ?array
	{
		if (!is_array($declaration))
		{
			return null;
		}

		$record = $declaration['byDocumentType'][implode('@', $documentType)] ?? $declaration;

		return is_array($record) ? $record : null;
	}

	private function findTriggerClass(string $type): ?string
	{
		if ($type === '')
		{
			return null;
		}

		$class = 'CBP' . $type;
		if (!class_exists($class) && !\CBPRuntime::getRuntime()->includeActivityFile($type))
		{
			return null;
		}

		return is_subclass_of($class, BaseTrigger::class) ? $class : null;
	}

	private function findCreateActivityClass(mixed $code): ?string
	{
		if (!is_string($code) || $code === '')
		{
			return null;
		}

		$class = 'CBP' . $code;
		if (!class_exists($class) && !\CBPRuntime::getRuntime()->includeActivityFile($code))
		{
			return null;
		}

		foreach (self::CONTRACT_METHODS as $method)
		{
			if (!method_exists($class, $method))
			{
				return null;
			}
		}

		return $class;
	}
}
