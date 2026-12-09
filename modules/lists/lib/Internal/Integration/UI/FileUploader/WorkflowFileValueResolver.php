<?php

declare(strict_types=1);

namespace Bitrix\Lists\Internal\Integration\UI\FileUploader;

use Bitrix\Main\Application;
use Bitrix\Main\Loader;
use Bitrix\Main\Security\Sign\BadSignatureException;
use Bitrix\UI\FileUploader\ControllerResolver;
use Bitrix\UI\FileUploader\PendingFile;
use Bitrix\UI\FileUploader\PendingFileCollection;
use Bitrix\UI\FileUploader\Uploader;

Loader::requireModule('ui');

/**
 * Turns the posted values of a file tile of a workflow parameter or constant into the signed ids of b_file
 * the bizproc file type extracts from the start form.
 *
 * A token becomes its temporary file. A number is taken only as the current default of a constant: any other file
 * of the portal is never bound. The signed ids are made on the server only and never reach the client.
 * The temporary files stay pending; the caller makes them persistent once the values are saved.
 *
 * The tile of a constant keeps its uploads by their tokens after a save, while the pinning takes the temporary files
 * away. So the session remembers which file each token of a saved constant became, and the next save of the form
 * takes such a token on the terms of a number: only while its file is the current default of that very constant.
 */
final class WorkflowFileValueResolver
{
	public const KIND_PARAMETER = 'parameter';
	public const KIND_CONSTANT = 'constant';

	private const CONTROLLER_NAME = 'lists.infrastructure.fileUploader.workflowFileUploaderController';
	private const PINNED_TOKENS_SESSION_KEY = 'LISTS_WORKFLOW_PINNED_FILE_TOKENS';

	/** @var array<int, PendingFileCollection> */
	private array $pendingFiles = [];

	/** @var array<int, array<string, array<string, int>>> Files of the tokens of constants by template and field. */
	private array $constantTokens = [];

	/**
	 * @param mixed $posted The value of LISTS_FILE_TILE_VALUE[bizproc<templateId>_<code>]: tokens and ids of b_file.
	 * @param mixed $currentDefault The Default of a constant: an id of b_file or a list of them.
	 * @return string|string[]|null Signed ids for the request of the start form; null for an empty single value.
	 */
	public function resolve(
		string $kind,
		int $iBlockId,
		int $templateId,
		string $fieldId,
		mixed $posted,
		mixed $currentDefault,
		bool $multiple,
	): string|array|null
	{
		$values = is_array($posted) ? array_values($posted) : [$posted];
		$tokens = array_values(array_unique(array_filter(
			$values,
			static fn($value): bool => is_string($value) && $value !== '' && !self::isNumber($value),
		)));
		$pendingFiles = $this->resolveTokens($kind, $iBlockId, $templateId, $fieldId, $tokens);
		$isConstant = $kind === self::KIND_CONSTANT;
		$defaultFileIds = $isConstant ? self::toFileIds($currentDefault) : [];
		$pinnedTokens =
			($isConstant && $tokens !== [])
				? (self::readPinnedTokens()[self::getPinnedTokensKey($iBlockId, $templateId, $fieldId)] ?? [])
				: []
		;

		$fileIds = [];
		$tokenFileIds = [];
		foreach ($values as $value)
		{
			if (self::isNumber($value))
			{
				$fileId = (int)$value;
				if (in_array($fileId, $defaultFileIds, true))
				{
					$fileIds[] = $fileId;
				}
			}
			elseif (is_string($value) && isset($pendingFiles[$value]))
			{
				$tokenFileIds[$value] = $pendingFiles[$value]->getFileId();
				$fileIds[] = $tokenFileIds[$value];
			}
			elseif (is_string($value) && in_array($pinnedTokens[$value] ?? null, $defaultFileIds, true))
			{
				$tokenFileIds[$value] = $pinnedTokens[$value];
				$fileIds[] = $tokenFileIds[$value];
			}
		}

		$fileIds = array_values(array_unique($fileIds));
		if (!$multiple)
		{
			$fileIds = array_slice($fileIds, 0, 1);
		}

		if ($isConstant)
		{
			$this->constantTokens[$templateId][self::getPinnedTokensKey($iBlockId, $templateId, $fieldId)] =
				array_filter($tokenFileIds, static fn(int $fileId): bool => in_array($fileId, $fileIds, true))
			;
		}

		foreach ($pendingFiles as $pendingFile)
		{
			if (in_array($pendingFile->getFileId(), $fileIds, true))
			{
				$this->pendingFiles[$templateId] ??= new PendingFileCollection();
				$this->pendingFiles[$templateId]->add($pendingFile);
			}
		}

		$signedIds = array_map(
			static fn(int $fileId): string => \CBPDocument::signParameters([$fileId]),
			$fileIds,
		);

		return $multiple ? $signedIds : ($signedIds[0] ?? null);
	}

	/**
	 * Temporary files the resolved values of the template are made of.
	 */
	public function getPendingFiles(int $templateId): PendingFileCollection
	{
		return $this->pendingFiles[$templateId] ?? new PendingFileCollection();
	}

	/**
	 * Pins the temporary files of the saved values of the template and remembers the files the tokens of its constants
	 * stand for, replacing what an earlier save of the same constant left.
	 */
	public function makePersistent(int $templateId): void
	{
		$this->getPendingFiles($templateId)->makePersistent();

		if (empty($this->constantTokens[$templateId]))
		{
			return;
		}

		$pinnedTokens = self::readPinnedTokens();
		foreach ($this->constantTokens[$templateId] as $key => $tokenFileIds)
		{
			if (empty($tokenFileIds))
			{
				unset($pinnedTokens[$key]);
			}
			else
			{
				$pinnedTokens[$key] = $tokenFileIds;
			}
		}

		$session = Application::getInstance()->getSession();
		if (empty($pinnedTokens))
		{
			$session->remove(self::PINNED_TOKENS_SESSION_KEY);
		}
		else
		{
			$session->set(self::PINNED_TOKENS_SESSION_KEY, $pinnedTokens);
		}
	}

	/**
	 * @return array<string, PendingFile> Valid temporary files by their tokens.
	 */
	private function resolveTokens(string $kind, int $iBlockId, int $templateId, string $fieldId, array $tokens): array
	{
		if (empty($tokens) || !in_array($kind, [self::KIND_PARAMETER, self::KIND_CONSTANT], true))
		{
			return [];
		}

		// a token is signed for the options of its controller, so a file of another field or template is not found
		$controller = ControllerResolver::createController(self::CONTROLLER_NAME, [
			'iBlockId' => $iBlockId,
			'templateId' => $templateId,
			'fieldId' => $fieldId,
			'kind' => $kind,
		]);
		if ($controller === null)
		{
			return [];
		}

		$uploader = new Uploader($controller);

		$resolved = [];
		foreach ($tokens as $token)
		{
			$pendingFile = self::findPendingFile($uploader, $token);
			if ($pendingFile !== null)
			{
				$resolved[$token] = $pendingFile;
			}
		}

		return $resolved;
	}

	/**
	 * A posted token may be anything: a signature the signer cannot even read names no file either.
	 */
	private static function findPendingFile(Uploader $uploader, string $token): ?PendingFile
	{
		try
		{
			$pendingFile = $uploader->getPendingFiles([$token])->get($token);
		}
		catch (BadSignatureException)
		{
			return null;
		}

		return $pendingFile?->getFileId() !== null ? $pendingFile : null;
	}

	/**
	 * @return array<string, array<string, int>> Files by the tokens the saves of each constant in this session kept.
	 */
	private static function readPinnedTokens(): array
	{
		$session = Application::getInstance()->getSession();
		$pinnedTokens =
			$session->has(self::PINNED_TOKENS_SESSION_KEY)
				? $session->get(self::PINNED_TOKENS_SESSION_KEY)
				: null
		;

		return is_array($pinnedTokens) ? $pinnedTokens : [];
	}

	private static function getPinnedTokensKey(int $iBlockId, int $templateId, string $fieldId): string
	{
		return $iBlockId . '_' . $templateId . '_' . $fieldId;
	}

	private static function isNumber(mixed $value): bool
	{
		return is_int($value) || (is_string($value) && preg_match('/^[0-9]+$/D', $value) === 1);
	}

	/**
	 * @return int[]
	 */
	private static function toFileIds(mixed $value): array
	{
		$fileIds = [];
		foreach (is_array($value) ? $value : [$value] as $single)
		{
			if (is_numeric($single) && (int)$single > 0)
			{
				$fileIds[] = (int)$single;
			}
		}

		return $fileIds;
	}
}
