<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Service\File;

use Bitrix\Bizproc\Internal\Service\File\VirtualDocumentFileSource;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Type\Date;

/**
 * Decides what /bitrix/tools/bizproc_show_file.php does with a request.
 *
 * A signed link is checked by its signature instead of the path hash h. An unsigned link passes the former
 * checks until the cutoff date of the option show_file_unsigned_until and is denied from that date on. The
 * branch of a virtual document is checked by the permissions of its workflows and takes no part in either.
 */
final class ShowFileAccessService
{
	public const OPTION_UNSIGNED_UNTIL = 'show_file_unsigned_until';
	public const DEFAULT_UNSIGNED_UNTIL = '2027-04-01';

	private const MODULE_ID = 'bizproc';
	private const DATE_FORMAT = 'Y-m-d';
	private const UNSAFE_NAME_CHARS = '/[^A-Za-z0-9_.-]+/i';
	private const WORKFLOW_FILES_DIR = 'bizproc_wf/';

	private readonly ShowFileLinkService $links;
	private readonly VirtualDocumentFileSource $virtualSource;
	private readonly Date $today;

	public function __construct(
		?ShowFileLinkService $links = null,
		?VirtualDocumentFileSource $virtualSource = null,
		?Date $today = null,
	)
	{
		$this->links = $links ?? new ShowFileLinkService();
		$this->virtualSource = $virtualSource ?? new VirtualDocumentFileSource();
		$this->today = $today ?? new Date();
	}

	public function getUnsignedUntil(): Date
	{
		$value = trim((string)Option::get(self::MODULE_ID, self::OPTION_UNSIGNED_UNTIL, ''));

		return $this->parseDate($value) ?? $this->parseDate(self::DEFAULT_UNSIGNED_UNTIL);
	}

	/**
	 * @param array $request the query of the script, as $_REQUEST holds it
	 */
	public function resolve(array $request, bool $isAuthorized): ShowFileVerdict
	{
		if (!$isAuthorized)
		{
			return ShowFileVerdict::deny('');
		}

		$rawFileName = $this->getString($request, 'f');
		$fileName = preg_replace(self::UNSAFE_NAME_CHARS, '', $rawFileName);
		$fileNameHash = preg_replace(self::UNSAFE_NAME_CHARS, '', $this->getString($request, 'hash'));
		$fileId = $this->getInt($request, 'i');
		$forceDownload = ($request['act'] ?? null) !== 'v';

		if ($fileId <= 0 || ($fileName === '' && $fileNameHash === ''))
		{
			return ShowFileVerdict::deny('Error1');
		}

		$bpId = $this->getInt($request, 'bp_id');
		$iblockId = $this->getInt($request, 'iblock_id');
		if ($bpId > 0 && $iblockId > 0 && $fileName !== '')
		{
			return $this->resolveVirtualDocumentFile($bpId, $iblockId, $fileName, $fileId, $forceDownload);
		}

		if ($this->links->isSigned($request))
		{
			// a wrong signature is told apart neither from a missing file nor from a wrong path hash
			if (!$this->links->isSignatureValid($fileId, $request[ShowFileLinkService::SIGNATURE_PARAM]))
			{
				return ShowFileVerdict::deny('Error5');
			}

			return $this->resolveFile($fileId, $rawFileName, $fileNameHash, null, $forceDownload);
		}

		if (!$this->isUnsignedAllowed())
		{
			return ShowFileVerdict::deny('Error5');
		}

		return $this->resolveFile(
			$fileId,
			$rawFileName,
			$fileNameHash,
			trim($this->getString($request, 'h')),
			$forceDownload
		);
	}

	private function resolveVirtualDocumentFile(
		int $bpId,
		int $iblockId,
		string $fieldName,
		int $fileId,
		bool $forceDownload,
	): ShowFileVerdict
	{
		if (!$this->virtualSource->isFileField($iblockId, $fieldName))
		{
			return ShowFileVerdict::deny('');
		}

		$files = $this->virtualSource->findFileIds($bpId, $iblockId, $fieldName);
		if ($files === null)
		{
			return ShowFileVerdict::deny('Error: BP not found');
		}

		$key = array_search($fileId, $files);
		if ($key === false)
		{
			return ShowFileVerdict::deny('Error: File not found');
		}

		return ShowFileVerdict::allow((int)$files[$key], $forceDownload);
	}

	/**
	 * @param string|null $pathHash the h of an unsigned link; null skips the check, as a signature replaces it
	 */
	private function resolveFile(
		int $fileId,
		string $rawFileName,
		string $fileNameHash,
		?string $pathHash,
		bool $forceDownload,
	): ShowFileVerdict
	{
		$file = \CFile::GetFileArray($fileId);
		if (!$file)
		{
			return ShowFileVerdict::deny('Error2: File not found');
		}

		if ($fileNameHash !== '')
		{
			$rawName = $fileNameHash;
			$checkName = md5((string)$file['FILE_NAME']);
		}
		else
		{
			$rawName = str_replace(' ', '+', trim($rawFileName));
			$checkName = str_replace(' ', '+', trim((string)$file['FILE_NAME']));
		}

		if (strcmp($checkName, $rawName) !== 0)
		{
			return ShowFileVerdict::deny('Error3');
		}

		$subdir = (string)($file['SUBDIR'] ?? '');
		if ($subdir === '')
		{
			return ShowFileVerdict::deny('Error4');
		}

		if (
			$pathHash !== null
			&& mb_substr($subdir, 0, mb_strlen(self::WORKFLOW_FILES_DIR)) !== self::WORKFLOW_FILES_DIR
			&& ($pathHash === '' || $pathHash !== md5($subdir))
		)
		{
			return ShowFileVerdict::deny('Error5');
		}

		return ShowFileVerdict::allow($file, $forceDownload);
	}

	private function isUnsignedAllowed(): bool
	{
		return $this->today->getTimestamp() < $this->getUnsignedUntil()->getTimestamp();
	}

	private function parseDate(string $value): ?Date
	{
		if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $matches))
		{
			return null;
		}

		if (!checkdate((int)$matches[2], (int)$matches[3], (int)$matches[1]))
		{
			return null;
		}

		return new Date($value, self::DATE_FORMAT);
	}

	private function getString(array $request, string $key): string
	{
		$value = $request[$key] ?? '';

		return is_scalar($value) ? (string)$value : '';
	}

	private function getInt(array $request, string $key): int
	{
		$value = $request[$key] ?? 0;

		return is_scalar($value) ? (int)$value : 0;
	}
}
