<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Provider\Delivery;

use Bitrix\Main\Application;
use Bitrix\Main\Engine\UrlManager;
use Bitrix\Main\HttpResponse;
use Bitrix\Main\Text\Emoji;
use Bitrix\StaffTrack\Internal\Integration\Disk\ExecutorProofFileResponse;
use Bitrix\StaffTrack\Internal\Integration\Disk\ExecutorProofThumbnail;
use Bitrix\StaffTrack\Internal\Integration\Disk\FileMapper;
use Bitrix\StaffTrack\Internal\Integration\Disk\FileResolver;
use Bitrix\StaffTrack\Internal\Repository\Delivery\ExecutorSubmissionRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\VisitRepository;
use Bitrix\StaffTrack\Internal\Service\CheckIn\LinkedCheckInReader;

/** @phpstan-import-type StoredSubmission from ExecutorSubmissionRepository */
final class ExecutorProofProvider
{
	public function get(ExecutorProofContext $context): ?array
	{
		$proof = $this->load($context);
		if ($proof === null)
		{
			return null;
		}

		$submittedAt = $proof['submission']['submittedAt']->getTimestamp();
		$files = FileResolver::loadForExecutorProof($proof['point']['FILE_IDS'], $proof['submission']['actorId']);
		$thumbnail = new ExecutorProofThumbnail();
		$attachments = [];
		foreach ($files as $id => $file)
		{
			$attachment = FileMapper::executorProofMetadata($id, $file);
			$hasPreview = $attachment['kind'] === 'video'
				|| ($attachment['kind'] === 'image' && $thumbnail->supports($file));
			$attachments[] = $attachment + [
				'previewUrl' => $hasPreview ? $this->fileUrl($context, $id, 'preview') : null,
				'downloadUrl' => $this->fileUrl($context, $id, 'download'),
			];
		}

		return [
			'markTime' => $submittedAt,
			'executorStatus' => $proof['submission']['executorStatus'],
			'comment' => Emoji::decode($proof['point']['DESCRIPTION'] ?? ''),
			'attachments' => $attachments,
		];
	}

	public function getFile(ExecutorProofContext $context, int $fileId, string $disposition): ?HttpResponse
	{
		if ($fileId <= 0 || !in_array($disposition, ['view', 'preview', 'download'], true))
		{
			return null;
		}

		$proof = $this->load($context);
		if ($proof === null || !in_array($fileId, $proof['point']['FILE_IDS'], true))
		{
			return null;
		}

		$file = FileResolver::loadForExecutorProof([$fileId], $proof['submission']['actorId'])[$fileId] ?? null;
		if ($file === null)
		{
			return null;
		}

		$metadata = FileMapper::executorProofMetadata($fileId, $file);
		if ($disposition !== 'download' && $metadata['kind'] === 'file')
		{
			return null;
		}

		if ($disposition === 'preview' && $metadata['kind'] === 'image')
		{
			return (new ExecutorProofThumbnail())->createResponse($file);
		}

		return new ExecutorProofFileResponse($file, $metadata['name'], $disposition !== 'download');
	}

	/** @return array{submission: StoredSubmission, point: array{DESCRIPTION: ?string, FILE_IDS: int[]}}|null */
	private function load(ExecutorProofContext $context): ?array
	{
		if ($context->actorId <= 0 || $context->visitId <= 0)
		{
			return null;
		}
		if (!(new DeliveriesAvailabilityProvider())->isAvailable($context->actorId))
		{
			return null;
		}

		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			$visit = (new VisitRepository())->get($context->visitId);
			if ($visit === null || $visit['state'] === VisitRepository::STATE_DRAFT)
			{
				return null;
			}
			if ((new DayProvider($context->actorId))->locate($context->visitId) === null)
			{
				return null;
			}

			$submission = (new ExecutorSubmissionRepository())->findByVisit($context->visitId);
			if ($submission === null)
			{
				return null;
			}

			$point = (new LinkedCheckInReader())->read(
				$submission['checkInId'],
				$submission['actorId'],
				$submission['submittedAt']->getTimestamp(),
			);

			return $point === null ? null : ['submission' => $submission, 'point' => $point];
		}
		finally
		{
			$pool->useMasterOnly(false);
		}
	}

	private function fileUrl(ExecutorProofContext $context, int $id, string $disposition): string
	{
		return UrlManager::getInstance()->create('stafftrack.Delivery.Run.getExecutorProofFile', [
			'fileId' => $id,
			'disposition' => $disposition,
			'visitId' => $context->visitId,
		])->getUri();
	}
}
