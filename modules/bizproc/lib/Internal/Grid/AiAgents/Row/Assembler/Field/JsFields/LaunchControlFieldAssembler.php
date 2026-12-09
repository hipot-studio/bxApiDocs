<?php

namespace Bitrix\Bizproc\Internal\Grid\AiAgents\Row\Assembler\Field\JsFields;

use Bitrix\Bizproc\Internal\AiAgent\Access\Dto\AccessState;
use Bitrix\Bizproc\Internal\Grid\AiAgents\AiAgentsGridHelper;
use Bitrix\Bizproc\Internal\Integration\Rag\Dto\KnowledgeBaseFileStatusDtoCollection;
use Bitrix\Bizproc\Internal\Integration\Rag\Dto\KnowledgeBaseFileStatusDto;
use Bitrix\Bizproc\Internal\Integration\Rag\FileStatus;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Type\DateTime;
use Bitrix\UI\Format\BBCode\Converter;

class LaunchControlFieldAssembler extends JsExtensionFieldAssembler
{
	protected function getExtensionClassName(): string
	{
		return 'LaunchControlField';
	}

	protected function getRenderParams($rawValue): array
	{
		$initialLaunchState = $this->getInitialLaunchState($rawValue);
		$params = [
			'agentId' => $this->getAgentId($rawValue),
			'canLaunchInitial' => $initialLaunchState === AiAgentsGridHelper::INITIAL_LAUNCH_STATE_ALLOWED,
			'initialLaunchState' => $initialLaunchState,
			'launchedAt' => $this->getLaunchedAt($rawValue),
			'ragFilesStatuses' => $this->getRagFilesStatuses($rawValue),
			'accessState' => $this->getAccessState($rawValue),
			'templateId' => (int)($rawValue['ID'] ?? 0),
		];

		return $params + $this->getConfirmationCardParams($params['accessState'], $rawValue);
	}

	private function getInitialLaunchState($rawValue): string
	{
		if (($rawValue['ACTIVATED_AT'] ?? null) !== null)
		{
			return AiAgentsGridHelper::INITIAL_LAUNCH_STATE_NONE;
		}

		$state = $rawValue['INITIAL_LAUNCH_STATE'] ?? null;
		if (in_array(
			$state,
			[AiAgentsGridHelper::INITIAL_LAUNCH_STATE_ALLOWED, AiAgentsGridHelper::INITIAL_LAUNCH_STATE_DENIED],
			true,
		))
		{
			return $state;
		}

		return AiAgentsGridHelper::INITIAL_LAUNCH_STATE_NONE;
	}

	private function getAccessState($rawValue): string
	{
		$state = $rawValue['ACCESS_STATE'] ?? null;

		return AccessState::tryFrom(is_string($state) ? $state : '')?->value ?? AccessState::None->value;
	}

	/**
	 * The card of the confirmation asks for an agent by name, so it carries that name, the description and
	 * the owner itself: the neighbouring columns may be hidden in the settings of the grid, and a card that
	 * leaned on them would come up empty.
	 *
	 * The description is stripped of its bb-markup, the same way the column of the agent strips it
	 * ({@see AgentInfoFieldAssembler}): the card draws it as text, and the tags of the owner would be read
	 * out to the asking user as they are written.
	 *
	 * Only the two states that ask for access need it; a member and a row without a state get nothing.
	 */
	private function getConfirmationCardParams(string $accessState, $rawValue): array
	{
		$asking = [AccessState::Requestable->value, AccessState::Declined->value];
		if (!in_array($accessState, $asking, true))
		{
			return [];
		}

		return [
			'agentName' => (string)($rawValue['NAME'] ?? ''),
			'agentDescription' => Converter::toPlainText((string)($rawValue['DESCRIPTION'] ?? '')),
			'ownerName' => $this->getOwnerName($rawValue),
		];
	}

	private function getOwnerName($rawValue): string
	{
		$owner = $rawValue['LAUNCHED_BY_USER_DATA'] ?? null;
		if (!is_array($owner))
		{
			return '';
		}

		$parts = [];
		foreach (['NAME', 'LAST_NAME'] as $key)
		{
			$part = trim((string)($owner[$key] ?? ''));
			if ($part !== '')
			{
				$parts[] = $part;
			}
		}

		return implode(' ', $parts);
	}

	protected function prepareColumnForExport($data): string
	{
		return '';
	}

	private function getLaunchedAt($rawValue): ?int
	{
		if ($rawValue['ACTIVATED_AT'] instanceof DateTime)
		{
			return $rawValue['ACTIVATED_AT']->getTimestamp();
		}

		return null;
	}

	private function getAgentId($rawValue): ?int
	{
		if (empty($rawValue['LAUNCHED_BY_USER_DATA'] ?? ''))
		{
			return $rawValue['ID'] ?? null;
		}

		return null;
	}

	private function getRagFilesStatuses($rawValue): ?array
	{
		$ragFilesStatuses = $rawValue['RAG_FILES_STATUS'] ?? null;

		if ($ragFilesStatuses instanceof KnowledgeBaseFileStatusDtoCollection)
		{
			$status = $ragFilesStatuses->getStatus();
			if (empty($status) || $status == FileStatus::Success)
			{
				return null;
			}

			$files = array_map(
				fn(KnowledgeBaseFileStatusDto $file) => [
					'fileName' => (string)$file->fileName,
					'status' => $file->status?->value,
					'statusMessage' => $this->getRagFileStatusMessage($file->status),
					'iconClass' => $this->getRagFileIconClass($file->status),
				],
				$ragFilesStatuses->getAll()
			);

			$status = $ragFilesStatuses->getStatus();

			return [
				'status' => $status?->value,
				'statusMessage' => $this->getRagFileCollectionStatusMessage($status),
				'descriptionMessage' => $this->getRagFileCollectionDescriptionMessage($status),
				'files' => $files,
				'iconClass' => $this->getRagFileCollectionIconClass($status),
			];
		}

		return null;
	}

	private function getRagFileCollectionIconClass(?FileStatus $status): string
	{
		return match ($status)
		{
			FileStatus::Uploading,
			FileStatus::Processing => 'process',
			FileStatus::Success => '',
			FileStatus::FailedUpload => 'cross',
			default => 'cross',
		};
	}

	private function getRagFileIconClass(?FileStatus $status): string
	{
		return match ($status)
		{
			FileStatus::Uploading,
			FileStatus::Processing => '--process',
			FileStatus::Success => '--check-m',
			FileStatus::FailedUpload => '--cross-m',
			default => '--cross-m',
		};
	}

	private function getRagFileStatusMessage(?FileStatus $status): ?string
	{
		$message = match ($status)
		{
			FileStatus::Uploading => 'BIZPROC_INTERNAL_AI_AGENTS_RAG_FILE_UPLOADING_STATUS',
			FileStatus::Processing => 'BIZPROC_INTERNAL_AI_AGENTS_RAG_FILE_PROCESSING_STATUS',
			FileStatus::Success => 'BIZPROC_INTERNAL_AI_AGENTS_RAG_FILE_SUCCESS_STATUS',
			FileStatus::FailedUpload => 'BIZPROC_INTERNAL_AI_AGENTS_RAG_FILE_FAILED_UPLOAD_STATUS',
			default => 'BIZPROC_INTERNAL_AI_AGENTS_RAG_FILE_NONE_STATUS',
		};

		return Loc::getMessage($message);
	}

	private function getRagFileCollectionStatusMessage(?FileStatus $status): ?string
	{
		$message = match ($status)
		{
			FileStatus::Uploading => 'BIZPROC_INTERNAL_AI_AGENTS_RAG_FILE_COLLECTION_UPLOADING_STATUS',
			FileStatus::Processing => 'BIZPROC_INTERNAL_AI_AGENTS_RAG_FILE_COLLECTION_PROCESSING_STATUS',
			FileStatus::FailedUpload => 'BIZPROC_INTERNAL_AI_AGENTS_RAG_FILE_COLLECTION_FAILED_UPLOAD_STATUS',
			default => null,
		};

		return $message ? Loc::getMessage($message) : null;
	}

	private function getRagFileCollectionDescriptionMessage(?FileStatus $status): ?string
	{
		$message = match ($status)
		{
			FileStatus::Uploading => 'BIZPROC_INTERNAL_AI_AGENTS_RAG_FILE_COLLECTION_UPLOADING_DESCRIPTION',
			FileStatus::Processing => 'BIZPROC_INTERNAL_AI_AGENTS_RAG_FILE_COLLECTION_PROCESSING_DESCRIPTION',
			FileStatus::FailedUpload => 'BIZPROC_INTERNAL_AI_AGENTS_RAG_FILE_COLLECTION_FAILED_UPLOAD_DESCRIPTION',
			default => null,
		};

		return $message ? Loc::getMessage($message) : null;
	}
}