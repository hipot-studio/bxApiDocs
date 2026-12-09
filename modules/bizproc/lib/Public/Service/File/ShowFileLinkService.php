<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Service\File;

use Bitrix\Main\Security\Sign\Signer;

/**
 * Owns the format of the links to /bitrix/tools/bizproc_show_file.php: every generator of such a link asks
 * this service, and the script checks the signature of a link through it.
 *
 * The signature covers the file id alone. The salt is not the one of the bizproc.file.show controller, so a
 * token of the controller does not open the script and the other way round.
 */
final class ShowFileLinkService
{
	public const SIGNATURE_PARAM = 'sig';

	private const SALT = 'bizproc.show_file.link';
	private const SCRIPT_PATH = '/bitrix/tools/bizproc_show_file.php';

	public function getSignature(int $fileId): string
	{
		return (new Signer())->getSignature((string)$fileId, self::SALT);
	}

	/**
	 * Any value of the parameter but an empty one marks the link as signed, an array included: such a link
	 * never falls back to the checks of an unsigned one.
	 */
	public function isSigned(array $request): bool
	{
		if (!array_key_exists(self::SIGNATURE_PARAM, $request))
		{
			return false;
		}

		$signature = $request[self::SIGNATURE_PARAM];

		return $signature !== null && $signature !== '';
	}

	public function isSignatureValid(int $fileId, mixed $signature): bool
	{
		if (!is_string($signature) || $signature === '' || preg_match('/[^0-9a-fA-F]/', $signature))
		{
			return false;
		}

		try
		{
			return (bool)(new Signer())->validate((string)$fileId, $signature, self::SALT);
		}
		catch (\Throwable)
		{
			return false;
		}
	}

	/**
	 * @param array $file a row of b_file: ID, FILE_NAME, SUBDIR
	 * @param bool $withNameHash adds the md5 of the file name, which the mobile application sends instead of f
	 */
	public function getUrl(array $file, bool $withNameHash = false): string
	{
		$fileId = (int)($file['ID'] ?? 0);
		$fileName = (string)($file['FILE_NAME'] ?? '');

		$url = self::SCRIPT_PATH . '?f=' . urlencode($fileName);
		if ($withNameHash)
		{
			$url .= '&hash=' . md5($fileName);
		}

		// h is still checked by the script for an unsigned link, it is kept until the cutoff date
		return $url
			. '&i=' . $fileId
			. '&h=' . md5((string)($file['SUBDIR'] ?? ''))
			. '&' . self::SIGNATURE_PARAM . '=' . $this->getSignature($fileId)
		;
	}

	/**
	 * @param array $file a row of b_file: ID, FILE_NAME, SUBDIR, ORIGINAL_NAME
	 * @return string BBCode of the link, an empty string for a row without an id
	 */
	public function getPrintableLink(array $file, bool $withNameHash = false): string
	{
		if ((int)($file['ID'] ?? 0) <= 0)
		{
			return '';
		}

		return '[url=' . $this->getUrl($file, $withNameHash) . ']'
			. htmlspecialcharsbx((string)($file['ORIGINAL_NAME'] ?? ''))
			. '[/url]'
		;
	}
}
