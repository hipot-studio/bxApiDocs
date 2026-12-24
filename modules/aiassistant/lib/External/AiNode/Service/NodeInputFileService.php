<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\External\AiNode\Service;

use Bitrix\AiAssistant\External\AiNode\Dto\MartaInputFileDto;
use Bitrix\AiAssistant\External\AiNode\Dto\NodeInputFileBatch;
use Bitrix\AiAssistant\External\AiNode\Dto\NodeInputFileTokenPayload;
use Closure;
use RuntimeException;

final class NodeInputFileService
{
	private readonly NodeInputFilePolicy $policy;
	private readonly NodeInputFileTokenService $tokenService;
	private readonly NodeInputFileMetadata $metadata;
	private readonly Closure $fileLoader;
	private readonly string $downloadUrl;

	public function __construct(
		string $downloadUrl,
		?NodeInputFilePolicy $policy = null,
		?NodeInputFileTokenService $tokenService = null,
		?Closure $fileLoader = null,
		?NodeInputFileMetadata $metadata = null,
	)
	{
		$this->policy = $policy ?? new NodeInputFilePolicy();
		$this->tokenService = $tokenService ?? new NodeInputFileTokenService();
		$this->metadata = $metadata ?? new NodeInputFileMetadata();
		$this->fileLoader = $fileLoader ?? static fn(int $fileId): array|false => \CFile::getFileArray($fileId);
		$this->downloadUrl = $downloadUrl;
	}

	/**
	 * @param list<int> $fileIds
	 */
	public function prepare(
		array $fileIds,
		int $userId,
		string $workflowId,
		string $activityName,
		string $requestId,
		int $expiresAt,
	): NodeInputFileBatch
	{
		$fileIds = array_values(array_unique($fileIds));
		if (in_array(false, array_map(static fn(int $fileId): bool => $fileId > 0, $fileIds), true))
		{
			throw new RuntimeException('Invalid input file reference.');
		}

		$this->policy->validateCount(count($fileIds));
		$files = [];
		foreach ($fileIds as $index => $fileId)
		{
			$file = ($this->fileLoader)($fileId);
			if (!is_array($file) || (int)($file['ID'] ?? 0) !== $fileId)
			{
				throw new RuntimeException('Input file is unavailable.');
			}

			$name = trim((string)($file['ORIGINAL_NAME'] ?? '')) ?: (string)($file['FILE_NAME'] ?? '');
			$size = (int)($file['FILE_SIZE'] ?? 0);
			$mimeType = trim((string)($file['CONTENT_TYPE'] ?? '')) ?: 'application/octet-stream';
			$width = (int)($file['WIDTH'] ?? 0);
			$height = (int)($file['HEIGHT'] ?? 0);
			$this->policy->validateFile($name, $size, $mimeType, $width, $height);
			$contentVersion = $this->metadata->buildContentVersion($file);
			$token = $this->tokenService->issue(new NodeInputFileTokenPayload(
				fileId: $fileId,
				contentVersion: $contentVersion,
				requestId: $requestId,
				userId: $userId,
				workflowId: $workflowId,
				activityName: $activityName,
			), $expiresAt);
			$files[] = new MartaInputFileDto(
				id: 'file-' . ($index + 1),
				name: $name,
				mimeType: $mimeType,
				size: $size,
				contentVersion: $contentVersion,
				downloadUrl: $this->downloadUrl,
				downloadToken: $token,
				image: $width > 0 && $height > 0 ? ['width' => $width, 'height' => $height] : null,
			);
		}

		return new NodeInputFileBatch($files, $this->policy->getDto());
	}
}
