<?php

namespace Bitrix\Bizproc\Script\Queue;

use Bitrix\Bizproc\Api\Enum\ErrorMessage;
use Bitrix\Bizproc\Script\Entity\EO_Script;
use Bitrix\Bizproc\Script\Entity\EO_ScriptQueueDocument;
use Bitrix\Bizproc\Script\Entity\ScriptQueueDocumentTable;
use Bitrix\Bizproc\Script\Entity\ScriptQueueTable;
use Bitrix\Bizproc\Script\Manager;
use Bitrix\Bizproc\Starter\Dto\ContextDto;
use Bitrix\Bizproc\Starter\Dto\DocumentDto;
use Bitrix\Bizproc\Starter\Enum\Scenario;
use Bitrix\Bizproc\Starter\Starter;
use Bitrix\Main;

final class Stepper extends Main\Update\Stepper
{
	protected static $moduleId = 'bizproc';

	public function execute(array &$result)
	{
		$params = $this->getOuterParams();
		$queueId = reset($params);
		$scriptId = next($params);

		$counters = ScriptQueueTable::getDocumentCounters($queueId);

		$result['count'] = $counters['all'];
		$result['steps'] = $counters['completed'];

		if ($result['steps'] >= $result['count'])
		{
			ScriptQueueTable::markCompleted($queueId);

			return self::FINISH_EXECUTION;
		}

		$script = Manager::getById($scriptId);

		if (!$script)
		{
			ScriptQueueTable::delete($queueId);

			return self::FINISH_EXECUTION;
		}

		$document = ScriptQueueTable::getNextQueuedDocument($queueId);

		if (!$document)
		{
			ScriptQueueTable::markCompleted($queueId);

			return self::FINISH_EXECUTION;
		}

		$claimed = ScriptQueueDocumentTable::updateByFilter(
			['=ID' => $document->getId(), '=STATUS' => Status::QUEUED],
			['STATUS' => Status::EXECUTING],
		);
		if ($claimed !== 1)
		{
			return self::CONTINUE_EXECUTION;
		}

		ScriptQueueTable::markExecuting($queueId);

		return $this->executeDocument($document, $script, $counters['queued'] > 1);
	}

	private function executeDocument(EO_ScriptQueueDocument $document, EO_Script $script, bool $hasNextDocument)
	{
		$document->fillQueue();
		$queue = $document->getQueue();

		if (!$queue)
		{
			// queue is deleted

			return self::FINISH_EXECUTION;
		}

		$documentType = $documentId = [$script->getModuleId(), $script->getEntity(), $script->getDocumentType()];
		$documentId[2] = $document->getDocumentId();

		$workflowId = null;
		$errors = [];

		$canStart = \CBPDocument::canUserOperateDocument(
			\CBPCanUserOperateOperation::StartWorkflow,
			$queue->getStartedBy(),
			$documentId
		);

		if ($canStart)
		{
			$startParameters = $queue->getWorkflowParameters();
			$copiedFileIds = [];
			if (!is_array($startParameters))
			{
				$startParameters = [];
			}

			$fileMetadata = $startParameters[ScriptQueueTable::FILE_METADATA_KEY] ?? null;
			unset($startParameters[ScriptQueueTable::FILE_METADATA_KEY]);
			if (is_array($fileMetadata))
			{
				$fileNames = $fileMetadata['names'] ?? [];
			}
			elseif ($hasNextDocument && $startParameters)
			{
				$script->fill('WORKFLOW_TEMPLATE');
				$fileNames = [];
				foreach ($script->getWorkflowTemplate()?->getParameters() ?? [] as $name => $definition)
				{
					if (($definition['Type'] ?? null) === 'file')
					{
						$fileNames[] = $name;
					}
				}
				if (!$fileNames)
				{
					$parameters = $queue->getWorkflowParameters();
					$parameters[ScriptQueueTable::FILE_METADATA_KEY] = ['names' => []];
					$queue->setWorkflowParameters($parameters)->save();
				}
			}
			else
			{
				$fileNames = [];
			}

			if ($fileNames)
			{
				$startParameters = $this->copyFileParameters($startParameters, $fileNames, $copiedFileIds);
			}

			if ($startParameters === null)
			{
				$errors[] = ['message' => ErrorMessage::CREATE_WORKFLOW->get()];
			}
			else
			{
				$starter =
					Starter::getByScenario(Scenario::onScript)
						->setDocument(new DocumentDto($documentId, $documentType))
						->setParameters($startParameters)
						->setValidateParameters(false)
						->setUser($queue->getStartedBy())
						->setTemplateIds([$script->getWorkflowTemplateId()])
						->setContext(new ContextDto('bizproc'))
				;
				$result = $starter->start();
				$workflowId = current($result->getWorkflowIds()) ?: null;
				if (!$result->isSuccess())
				{
					$errors = array_map(static fn($message) => ['message' => $message], $result->getErrorMessages());
				}
				if (!$workflowId)
				{
					foreach ($copiedFileIds as $copiedFileId)
					{
						\CFile::Delete($copiedFileId);
					}
				}
			}
			}
			else
			{
				$errors[] = ['message' => ErrorMessage::START_ACCESS_DENIED->get()];
			}

		if (!$workflowId && !$errors)
		{
			$errors[] = ['message' => ErrorMessage::CREATE_WORKFLOW->get()];
		}

		if ($workflowId)
		{
			$document->setWorkflowId($workflowId);
			$document->setStatus(Status::COMPLETED);
		}

		if ($errors)
		{
			$document->setStatus(Status::FAULT);
			$document->setStatusMessage(reset($errors)['message']);
		}

		$document->save();

		return self::CONTINUE_EXECUTION;
	}

	private function copyFileParameters(array $parameters, array $fileNames, array &$copiedFileIds): ?array
	{
		foreach ($fileNames as $name)
		{
			if (!isset($parameters[$name]))
			{
				continue;
			}

			$value = $parameters[$name];
			$fileIds = is_array($value) ? $value : [$value];
			foreach ($fileIds as &$fileId)
			{
				if (!is_numeric($fileId) || (int)$fileId <= 0)
				{
					continue;
				}
				$file = \CFile::GetByID($fileId)->fetch();
				if (($file['MODULE_ID'] ?? null) !== 'bizproc')
				{
					continue;
				}

				$copyId = \CFile::CloneFile((int)$fileId);
				if (!$copyId)
				{
					foreach ($copiedFileIds as $copiedFileId)
					{
						\CFile::Delete($copiedFileId);
					}
					$copiedFileIds = [];

					return null;
				}

				$copiedFileIds[] = $fileId = $copyId;
			}
			unset($fileId);
			$parameters[$name] = is_array($value) ? $fileIds : $fileIds[0];
		}

		return $parameters;
	}

	public static function getTitle()
	{
		return "Script queues";
	}
}
