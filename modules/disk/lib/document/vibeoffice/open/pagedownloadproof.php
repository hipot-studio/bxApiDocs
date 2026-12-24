<?php

declare(strict_types=1);

namespace Bitrix\Disk\Document\Vibeoffice\Open;

use Bitrix\Main\Application;
use Bitrix\Main\Security\Sign\BadSignatureException;
use Bitrix\Main\Security\Sign\Signer;

/** Carries the classic page's already issued local action across an AJAX open. It grants no access. */
final class PageDownloadProof
{
	public static function issue(EntryAdmission $source, string $downloadUrl): ?string
	{
		if ($downloadUrl === '' || EditorPresentation::localUrl($downloadUrl) === '')
		{
			return null;
		}
		$salt = self::scope($source);
		return $salt === null ? null : (new Signer())->sign(base64_encode($downloadUrl), $salt);
	}

	public static function restore(EntryAdmission $source, ?string $proof): string
	{
		if ($proof === null || $proof === '')
		{
			return '';
		}
		$salt = self::scope($source);
		if ($salt === null)
		{
			return '';
		}
		try
		{
			$url = base64_decode((new Signer())->unsign($proof, $salt), true);
			return $url === false ? '' : EditorPresentation::localUrl($url);
		}
		catch (BadSignatureException)
		{
			return '';
		}
	}

	private static function scope(EntryAdmission $source): ?string
	{
		if ($source->channel !== 'external' || $source->link === null
			|| Application::getInstance()->getKernelSession()->getId() === '')
		{
			return null;
		}
		// This already includes browser, viewer, channel, link kind and all selected source IDs.
		$scope = $source->viewFingerprint();
		$address = $source->shortLink?->getCode() ?? $source->link->getHash();
		if ($scope === null)
		{
			return null;
		}
		// Signer accepts at most 50 salt characters. This is seven characters plus the complete digest (43).
		$digest = hash('sha256', $scope . '|' . $address, true);
		return 'dvo.p1.' . rtrim(strtr(base64_encode($digest), '+/', '-_'), '=');
	}
}
